<?php

/**
 * The plugin bootstrap file
 *
 * This file is read by WordPress to generate the plugin information in the plugin
 * admin area. This file also includes all of the dependencies used by the plugin,
 * registers the activation and deactivation functions, and defines a function
 * that starts the plugin.
 *
 * @link              https://captaincore.io
 * @since             0.1.0
 * @package           Captaincore
 *
 * @wordpress-plugin
 * Plugin Name:       CaptainCore Manager
 * Plugin URI:        https://captaincore.io
 * Description:       WordPress management toolkit for geeky maintenance professionals.
 * Version:           1.1.1
 * Author:            Austin Ginder
 * Author URI:        https://austinginder.com
 * License:           MIT License
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       captaincore
 * Domain Path:       /languages
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// Keep in sync with the Version plugin header above and manifest.json.
define( 'CAPTAINCORE_VERSION', '1.1.1' );

function activate_captaincore() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-captaincore-activator.php';
	Captaincore_Activator::activate();
	flush_rewrite_rules();
}

function deactivate_captaincore() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-captaincore-deactivator.php';
	Captaincore_Deactivator::deactivate();
}

register_activation_hook( __FILE__, 'activate_captaincore' );
register_deactivation_hook( __FILE__, 'deactivate_captaincore' );
require plugin_dir_path( __FILE__ ) . 'includes/class-captaincore.php';
require plugin_dir_path( __FILE__ ) . 'app/Router.php';
new CaptainCore\Router();
add_action( 'plugins_loaded', [ 'CaptainCore\StatusPage', 'init' ] ); // after the autoloader

/**
 * Begins execution of the plugin.
 *
 * Since everything within the plugin is registered via hooks,
 * then kicking off the plugin from this point in the file does
 * not affect the page life cycle.
 *
 * @since    0.1.0
 */

( new Captaincore )->run();

require plugin_dir_path( __FILE__ ) . 'vendor/autoload.php';
require 'includes/Parsedown.php';
require plugin_dir_path( __FILE__ ) . 'includes/class-captaincore-manager-updater.php';

CaptainCore\McpAuth::boot();

/**
 * Run any pending database migrations automatically. DB::upgrade() self-gates
 * on the captaincore_db_version site option, so a current schema costs one
 * option read and nothing else.
 *
 * NOT hooked to the upgrader hooks: after a plugin update the OLD code is still
 * loaded in memory, so the new schema definition only exists on the request
 * AFTER the update completes. This is that next request.
 *
 * Hooked to BOTH init and admin_init, because admin_init fires only on
 * /wp-admin requests and almost nothing here is one. Operators work in the
 * /account SPA (a front-end rewrite), the CLI posts to the REST ingest, and the
 * fleet cron shells out to `wp captaincore ...` — none of those reach
 * admin_init, so on admin_init alone a schema release could sit un-migrated
 * until somebody happened to open wp-admin. init covers all four.
 */
function captaincore_maybe_upgrade_db() {
	// Cheapest gates first: on init this runs for every front-end request, and
	// anonymous traffic must not pay for the option read below.
	//
	// WP-CLI has no user context and is already root-equivalent. Everything else
	// has to be an authenticated network administrator, because init and
	// admin_init BOTH run before the authentication check in admin-ajax.php,
	// admin-post.php and the REST API — without this an unauthenticated request
	// could trigger the migration pass.
	if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		if ( wp_doing_ajax() || wp_doing_cron() || ! is_user_logged_in() ) {
			return;
		}
		if ( ! current_user_can( is_multisite() ? 'manage_network' : 'manage_options' ) ) {
			return;
		}
	}
	if ( (int) get_site_option( 'captaincore_db_version' ) >= CaptainCore\DB::REQUIRED_VERSION ) {
		return;
	}
	// add_site_option only succeeds when the option does not exist, so exactly
	// one request takes the lock. A stale lock is reclaimed after 15 minutes so
	// a fatal mid-migration cannot wedge upgrades permanently.
	if ( ! add_site_option( 'captaincore_db_upgrade_lock', time() ) ) {
		$lock_started = (int) get_site_option( 'captaincore_db_upgrade_lock' );
		if ( $lock_started && ( time() - $lock_started ) < 15 * MINUTE_IN_SECONDS ) {
			return;
		}
		update_site_option( 'captaincore_db_upgrade_lock', time() );
	}
	$result = '';
	try {
		// upgrade() returns rather than echoes, but dbDelta itself can emit a
		// warning, and this may be running mid-page. Swallow anything printed.
		ob_start();
		$result = CaptainCore\DB::upgrade();
	} catch ( \Throwable $e ) {
		// A failed migration must not white-screen the dashboard it fired on.
		$result = $e->getMessage();
	} finally {
		ob_end_clean();
		delete_site_option( 'captaincore_db_upgrade_lock' );
	}
	// Success and failure both come back as strings, so ask the schema itself
	// whether the pass landed rather than trying to read the message.
	if ( (int) get_site_option( 'captaincore_db_version' ) < CaptainCore\DB::REQUIRED_VERSION ) {
		error_log( 'CaptainCore schema upgrade did not complete: ' . (string) $result );
	}
}
add_action( 'init', 'captaincore_maybe_upgrade_db' );
add_action( 'admin_init', 'captaincore_maybe_upgrade_db' );

// Hourly check behind captaincore_update_queue_fallback(). It returns at once
// whenever the system cron builds the queue, as it does on anchor.host.
function captaincore_schedule_update_queue_fallback() {
	if ( ! wp_next_scheduled( 'captaincore_update_queue_fallback' ) ) {
		wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', 'captaincore_update_queue_fallback' );
	}
}
add_action( 'init', 'captaincore_schedule_update_queue_fallback' );

// Daily: forget fleet spam signals no site has reported for 90 days, so the table
// holds a rolling window instead of growing with every sync.
function captaincore_schedule_spam_signals_prune() {
	if ( ! wp_next_scheduled( 'captaincore_spam_signals_prune' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'captaincore_spam_signals_prune' );
	}
}
add_action( 'init', 'captaincore_schedule_spam_signals_prune' );
add_action( 'captaincore_spam_signals_prune', function () {
	CaptainCore\SpamSignals::prune();
} );

function captaincore_cron_run() {
	CaptainCore\Accounts::auto_switch_plans();
    CaptainCore\Accounts::process_renewals();
    CaptainCore\Accounts::process_pending_ach_payments();
    CaptainCore\Scripts::run_scheduled();
}
add_action( 'captaincore_cron', 'captaincore_cron_run' );

// Hook to run Mailgun verify at a later time
add_action( 'schedule_mailgun_verify', '\CaptainCore\Providers\Mailgun::verify', 10, 3 );

// Hook to run Mailgun setup retry if rate-limited
add_action( 'schedule_mailgun_retry', '\CaptainCore\Providers\Mailgun::setup', 10, 1 );

/* -------------------------------------------------------------------------
 *  WP-CLI COMMANDS
 * ------------------------------------------------------------------------- */
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'captaincore web-risk-check', [ 'CaptainCore\WebRiskCheck', 'run' ] );
	WP_CLI::add_command( 'captaincore scheduled-reports', 'CaptainCore\ScheduledReportsCLI' );
	WP_CLI::add_command( 'captaincore top-plugins', 'CaptainCore\TopPluginsCLI' );
	WP_CLI::add_command( 'captaincore scan-queue', 'CaptainCore\ScanQueueCLI' );
	WP_CLI::add_command( 'captaincore component-queue', 'CaptainCore\ComponentQueueCLI' );
	WP_CLI::add_command( 'captaincore update-queue', 'CaptainCore\UpdateQueueCLI' );
	WP_CLI::add_command( 'captaincore restic-cache', 'CaptainCore\ResticCacheCLI' );
	WP_CLI::add_command( 'captaincore security-log-sizes', 'CaptainCore\SecurityLogCLI' );
	WP_CLI::add_command( 'captaincore error-log-sizes', 'CaptainCore\ErrorLogCLI' );
	WP_CLI::add_command( 'captaincore mu-manifest-generate', 'CaptainCore\MuManifestCLI' );
	WP_CLI::add_command( 'captaincore dns', 'CaptainCore\DnsCLI' );
	WP_CLI::add_command( 'captaincore dns-replica', 'CaptainCore\DnsReplicaCLI' );
	WP_CLI::add_command( 'captaincore mailgun', 'CaptainCore\MailgunCLI' );
	WP_CLI::add_command( 'captaincore provider-sync', 'CaptainCore\ProviderSyncCLI' );
	WP_CLI::add_command( 'captaincore remote', 'CaptainCore\RemoteCLI' );
	WP_CLI::add_command( 'captaincore site-label', 'CaptainCore\SiteLabelCLI' );
	WP_CLI::add_command( 'captaincore network', 'CaptainCore\NetworkCLI' );
	WP_CLI::add_command( 'captaincore session-alerts', 'CaptainCore\SessionAlertsCLI' );
	WP_CLI::add_command( 'captaincore spam-signals', 'CaptainCore\SpamSignalsCLI' );
	WP_CLI::add_command( 'captaincore core-update-runs', 'CaptainCore\CoreUpdateRunsCLI' );
	WP_CLI::add_command( 'captaincore orphan-rows', 'CaptainCore\OrphanRowsCLI' );
	WP_CLI::add_command( 'captaincore malware-findings', 'CaptainCore\MalwareFindingsCLI' );
	WP_CLI::add_command( 'captaincore chat', 'CaptainCore\ChatCLI' );
	WP_CLI::add_command( 'captaincore ai-relay', 'CaptainCore\AiRelayCLI' );
	WP_CLI::add_command( 'captaincore restart-php', 'CaptainCore\RestartPhpCLI' );
	WP_CLI::add_command( 'captaincore status', 'CaptainCore\StatusPageCLI' );
}

/* -------------------------------------------------------------------------
 *  CUSTOM EMAIL TRIGGERS
 * ------------------------------------------------------------------------- */

function captaincore_failed_notify( $order_id, $old_status, $new_status ){
    if ( $new_status == 'failed' and $old_status != "failed" ){
		$order      = wc_get_order( $order_id );
		$account_id = $order->get_meta( "captaincore_account_id" );
		( new CaptainCore\Account( $account_id, true ) )->failed_notify( $order_id );
    }
}
add_action( 'woocommerce_order_status_changed', 'captaincore_failed_notify', 10, 3);

// 1. Customer Receipt (When order is marked completed)
add_action( 'woocommerce_order_status_completed', function( $order_id ) {
    $order = wc_get_order( $order_id );
    // Ensure we don't send duplicates if status bounces, check meta
    if ( $order && $order->get_meta( 'captaincore_account_id' ) && ! $order->get_meta( '_captaincore_receipt_sent' ) ) {
        \CaptainCore\Mailer::send_customer_receipt( $order_id );
        $order->update_meta_data( '_captaincore_receipt_sent', 'true' );
        $order->save();
    }
}, 20, 1 );

// 2. Customer Refund Notification (When a refund is created)
add_action( 'woocommerce_order_refunded', function( $order_id, $refund_id ) {
    $order = wc_get_order( $order_id );
    // Only send for CaptainCore managed orders
    if ( $order && $order->get_meta( 'captaincore_account_id' ) ) {
        \CaptainCore\Mailer::send_customer_refund( $order_id, $refund_id );
    }
}, 10, 2 );

// Disable WooCommerce refund emails for CaptainCore managed orders
add_filter( 'woocommerce_email_enabled_customer_refunded_order', function( $enabled, $order ) {
    if ( $order && $order->get_meta( 'captaincore_account_id' ) ) {
        return false;
    }
    return $enabled;
}, 10, 2 );

// 3. Newsletter Email (When a post is published)
function captaincore_send_newsletter_on_publish( $new_status, $old_status, $post ) {
    // Only trigger on new publish, not updates to already published posts
    if ( $new_status !== 'publish' || $old_status === 'publish' ) {
        return;
    }

    // Only for standard posts
    if ( $post->post_type !== 'post' ) {
        return;
    }

    // Prevent duplicate sends
    if ( get_post_meta( $post->ID, '_captaincore_newsletter_sent', true ) ) {
        return;
    }

    // Get all email subscribers
    $subscribers = get_users( [ 'role' => 'email_subscriber' ] );

    if ( empty( $subscribers ) ) {
        return;
    }

    // Send to each subscriber
    foreach ( $subscribers as $user ) {
        \CaptainCore\Mailer::send_new_post_notification( $post->ID, $user );
    }

    // Store send history as JSON for admin display
    $send_history = [
        'sent_at'          => current_time( 'mysql' ),
        'recipient_count'  => count( $subscribers ),
    ];
    update_post_meta( $post->ID, '_captaincore_newsletter_sent', wp_json_encode( $send_history ) );
}
add_action( 'transition_post_status', 'captaincore_send_newsletter_on_publish', 10, 3 );

/* -------------------------------------------------------------------------
 *  EMAIL SUBSCRIPTION MANAGEMENT (Legacy wp-signup.php handlers)
 *  Note: New unsubscribe links use REST API at /wp-json/captaincore/v1/email/subscription
 *  These handlers remain for backward compatibility with old email links.
 * ------------------------------------------------------------------------- */

/**
 * Manage subscription to email newsletters (subscribe/unsubscribe via token)
 * Legacy handler - redirects to REST API endpoint
 */
function captaincore_subscription_management() {
    global $pagenow;

    if ( 'wp-signup.php' !== $pagenow || ! isset( $_GET['id'], $_GET['email'], $_GET['token'], $_GET['action'] ) ) {
        return;
    }

    // Redirect to REST API endpoint for processing
    $redirect_url = add_query_arg( [
        'id'     => absint( $_GET['id'] ),
        'email'  => sanitize_email( $_GET['email'] ),
        'token'  => sanitize_text_field( $_GET['token'] ),
        'action' => sanitize_text_field( $_GET['action'] )
    ], rest_url( 'captaincore/v1/email/subscription' ) );

    wp_redirect( $redirect_url );
    exit;
}
add_action( 'init', 'captaincore_subscription_management' );

/**
 * Manage subscription signup via Gravity Forms confirmation
 */
function captaincore_subscription_signup() {
    if ( ! isset( $_GET['entry_email'], $_GET['entry_id'], $_GET['action'] ) ) {
        return;
    }

    if ( ! in_array( $_GET['action'], [ 'subscribe_confirm', 'unsubscribe' ], true ) ) {
        return;
    }

    if ( ! class_exists( 'GFAPI' ) ) {
        return;
    }

    // The confirmation link is emailed to the submitted address, so possession of
    // it is the proof here. The pair still has to be guessed rather than known,
    // though - entry ids are sequential - so cap how fast that can be tried.
    $throttle_key = 'cc_subsignup_' . md5( CaptainCore\GeoIP::client_ip() );
    if ( (int) get_transient( $throttle_key ) >= 20 ) {
        wp_die( "<p style='text-align:center'>Too many attempts. Try again later.</p>", "Manage subscription" );
    }
    set_transient( $throttle_key, (int) get_transient( $throttle_key ) + 1, 900 );

    $entry   = GFAPI::get_entry( absint( $_GET['entry_id'] ) );
    $form_id = $entry['form_id'] ?? null;

    // Verify Form ID #4 (newsletter signup form)
    if ( $form_id != '4' ) {
        wp_die( "<p style='text-align:center'>Invalid email subscription signup link.</p>", "Manage subscription" );
    }

    $email = sanitize_email( $_GET['entry_email'] );
    if ( ! $entry || empty( $entry[2] ) || $entry[2] !== $email ) {
        wp_die( "<p style='text-align:center'>Invalid email subscription signup link.</p>", "Manage subscription" );
    }

    $user = get_user_by( 'email', $email );

    // Create user if needed
    if ( ! $user ) {
        // Without an explicit password the account is stored with a hash of the
        // empty string. wp_authenticate() rejects an empty password, so it is
        // not a way in today, but it should not be one tomorrow either.
        $user_id = wp_insert_user( [
            'user_login' => $email,
            'user_email' => $email,
            'user_pass'  => wp_generate_password( 24, true, true ),
            'role'       => 'email_subscriber',
        ] );
        if ( is_wp_error( $user_id ) ) {
            wp_die( "<p style='text-align:center'>Could not complete the subscription.</p>", "Manage subscription" );
        }
        $user = get_user_by( 'ID', $user_id );
    }

    $user_token = wp_hash( $user->user_registered );
    $user_id    = $user->ID;
    $user_email = $user->user_email;
    $base_url   = rest_url( 'captaincore/v1/email/subscription' );

    if ( $_GET['action'] === 'subscribe_confirm' ) {
        $user->add_role( 'email_subscriber' );
        $unsubscribe_url = add_query_arg( [
            'id'     => $user_id,
            'email'  => $user_email,
            'token'  => $user_token,
            'action' => 'unsubscribe'
        ], $base_url );
        $html = "<p style='text-align:center'>Your email <strong>{$email}</strong> has been subscribed.<br>
            <small>Click here to <a href='{$unsubscribe_url}'>unsubscribe</a></small></p>";
        wp_die( $html, "Subscribe to email newsletters" );
    }
}
add_action( 'init', 'captaincore_subscription_signup' );

// Allow wp-signup.php through Perfmatters login URL hiding for subscription confirmations
add_filter( 'perfmatters_login_url', function( $enabled ) {
    if ( isset( $_GET['entry_email'], $_GET['entry_id'], $_GET['action'] ) && in_array( $_GET['action'], [ 'subscribe_confirm', 'unsubscribe' ], true ) ) {
        return false;
    }
    return $enabled;
} );

/**
 * Register meta box for newsletter send history on post edit screen
 */
function captaincore_newsletter_meta_box() {
    add_meta_box(
        'captaincore_newsletter_status',
        'Newsletter Status',
        'captaincore_newsletter_meta_box_callback',
        'post',
        'side',
        'default'
    );
}
add_action( 'add_meta_boxes', 'captaincore_newsletter_meta_box' );

/**
 * Display newsletter send history in meta box
 */
function captaincore_newsletter_meta_box_callback( $post ) {
    $send_history   = get_post_meta( $post->ID, '_captaincore_newsletter_sent', true );
    $editor_history = get_post_meta( $post->ID, '_captaincore_newsletter_sent_editors', true );
    $current_user   = wp_get_current_user();
    
    // Show subscriber count
    $subscribers = get_users( [ 'role' => 'email_subscriber' ] );
    $count = count( $subscribers );

    if ( empty( $send_history ) ) {
        echo '<p style="color: #666;">Newsletter has not been sent for this post.</p>';
        
        // Show editor review status if sent
        if ( ! empty( $editor_history ) ) {
            $editor_data = json_decode( $editor_history, true );
            if ( is_array( $editor_data ) && isset( $editor_data['sent_at'] ) ) {
                $formatted_date = date_i18n( 'F j, Y \a\t g:i a', strtotime( $editor_data['sent_at'] ) );
                echo '<div style="background: #e7f3ff; border: 1px solid #b3d7ff; padding: 8px 10px; border-radius: 4px; margin-bottom: 12px;">';
                echo '<p style="margin: 0; font-size: 12px; color: #004085;">';
                echo '<strong>Sent to editors for review</strong><br>';
                echo '<span style="color: #666;">' . esc_html( $formatted_date ) . '</span>';
                echo '</p>';
                echo '</div>';
            }
        }
        
        if ( $count > 0 ) {
            echo '<p style="color: #666; font-size: 12px;">There are currently <strong>' . $count . '</strong> email subscribers.</p>';
        }
    } else {
        $history = json_decode( $send_history, true );

        if ( is_array( $history ) && isset( $history['sent_at'] ) ) {
            $sent_at         = $history['sent_at'];
            $recipient_count = $history['recipient_count'] ?? 0;
            $formatted_date  = date_i18n( 'F j, Y \a\t g:i a', strtotime( $sent_at ) );

            echo '<div style="background: #d4edda; border: 1px solid #c3e6cb; padding: 10px; border-radius: 4px; margin-bottom: 12px;">';
            echo '<p style="margin: 0 0 5px; color: #155724;"><strong>Sent successfully</strong></p>';
            echo '<p style="margin: 0; font-size: 12px; color: #155724;">';
            echo 'Sent <strong>' . $recipient_count . '</strong> email' . ( $recipient_count !== 1 ? 's' : '' ) . '<br>';
            echo '<span style="color: #666;">' . esc_html( $formatted_date ) . '</span>';
            echo '</p>';
            echo '</div>';
        } else {
            // Legacy format (just timestamp string)
            echo '<p style="color: #155724; margin-bottom: 12px;">Newsletter sent on ' . esc_html( $send_history ) . '</p>';
        }
    }

    // Manual send section (admin only)
    if ( current_user_can( 'manage_options' ) ) {
        wp_nonce_field( 'captaincore_newsletter_send', 'captaincore_newsletter_nonce' );
        
        // Get editor count
        $editors = get_users( [ 'role' => 'editor' ] );
        $editor_count = count( $editors );
        
        echo '<div style="border-top: 1px solid #ddd; padding-top: 12px; margin-top: 12px;">';
        echo '<p style="margin: 0 0 8px; font-weight: 600; font-size: 12px;">Manual Send</p>';
        
        // Preview to self
        echo '<div style="margin-bottom: 10px;">';
        echo '<button type="button" class="button" id="captaincore-send-preview" data-post-id="' . esc_attr( $post->ID ) . '" style="width: 100%;">Send Preview to Me</button>';
        echo '<p style="margin: 4px 0 0; font-size: 11px; color: #666;">Sends to: ' . esc_html( $current_user->user_email ) . '</p>';
        echo '</div>';
        
        // Send to editors for review
        if ( $editor_count > 0 ) {
            echo '<div style="margin-bottom: 10px;">';
            echo '<button type="button" class="button" id="captaincore-send-editors" data-post-id="' . esc_attr( $post->ID ) . '" style="width: 100%;">Send to Editors (' . $editor_count . ')</button>';
            echo '<p style="margin: 4px 0 0; font-size: 11px; color: #666;">Send preview to editors for review.</p>';
            echo '</div>';
        }
        
        // Send to all subscribers
        if ( $count > 0 ) {
            echo '<div style="margin-bottom: 10px;">';
            echo '<button type="button" class="button" id="captaincore-send-all" data-post-id="' . esc_attr( $post->ID ) . '" style="width: 100%;">Send to All Subscribers (' . $count . ')</button>';
            echo '<p style="margin: 4px 0 0; font-size: 11px; color: #666;">This will send immediately to all subscribers.</p>';
            echo '</div>';
        }
        
        // Send to custom email
        echo '<div style="margin-top: 15px; padding-top: 12px; border-top: 1px solid #ddd;">';
        echo '<p style="margin: 0 0 8px; font-weight: 600; font-size: 12px;">Send to Email</p>';
        echo '<div style="display: flex; gap: 5px;">';
        echo '<input type="email" id="captaincore-custom-email" placeholder="email@example.com" style="flex: 1; min-width: 0;">';
        echo '<button type="button" class="button" id="captaincore-send-custom" data-post-id="' . esc_attr( $post->ID ) . '">Send</button>';
        echo '</div>';
        echo '</div>';
        
        echo '<div id="captaincore-newsletter-status" style="margin-top: 10px;"></div>';
        echo '</div>';
        
        // Inline JavaScript for AJAX
        ?>
        <script type="text/javascript">
        jQuery(document).ready(function($) {
            $('#captaincore-send-preview').on('click', function() {
                var button = $(this);
                var postId = button.data('post-id');
                var statusDiv = $('#captaincore-newsletter-status');
                
                button.prop('disabled', true).text('Sending...');
                statusDiv.html('');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'captaincore_send_newsletter_preview',
                        post_id: postId,
                        send_to: 'preview',
                        nonce: $('#captaincore_newsletter_nonce').val()
                    },
                    success: function(response) {
                        button.prop('disabled', false).text('Send Preview to Me');
                        if (response.success) {
                            statusDiv.html('<div style="background: #d4edda; border: 1px solid #c3e6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #155724;">' + response.data.message + '</div>');
                        } else {
                            statusDiv.html('<div style="background: #f8d7da; border: 1px solid #f5c6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #721c24;">' + response.data.message + '</div>');
                        }
                    },
                    error: function() {
                        button.prop('disabled', false).text('Send Preview to Me');
                        statusDiv.html('<div style="background: #f8d7da; border: 1px solid #f5c6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #721c24;">An error occurred. Please try again.</div>');
                    }
                });
            });
            
            $('#captaincore-send-editors').on('click', function() {
                var button = $(this);
                var postId = button.data('post-id');
                var statusDiv = $('#captaincore-newsletter-status');
                
                button.prop('disabled', true).text('Sending...');
                statusDiv.html('');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'captaincore_send_newsletter_preview',
                        post_id: postId,
                        send_to: 'editors',
                        nonce: $('#captaincore_newsletter_nonce').val()
                    },
                    success: function(response) {
                        button.prop('disabled', false).text('Send to Editors');
                        if (response.success) {
                            statusDiv.html('<div style="background: #d4edda; border: 1px solid #c3e6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #155724;">' + response.data.message + '</div>');
                        } else {
                            statusDiv.html('<div style="background: #f8d7da; border: 1px solid #f5c6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #721c24;">' + response.data.message + '</div>');
                        }
                    },
                    error: function() {
                        button.prop('disabled', false).text('Send to Editors');
                        statusDiv.html('<div style="background: #f8d7da; border: 1px solid #f5c6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #721c24;">An error occurred. Please try again.</div>');
                    }
                });
            });
            
            $('#captaincore-send-all').on('click', function() {
                var button = $(this);
                var postId = button.data('post-id');
                var statusDiv = $('#captaincore-newsletter-status');
                
                if (!confirm('Are you sure you want to send this newsletter to all subscribers? This cannot be undone.')) {
                    return;
                }
                
                button.prop('disabled', true).text('Sending...');
                statusDiv.html('');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'captaincore_send_newsletter_preview',
                        post_id: postId,
                        send_to: 'all',
                        nonce: $('#captaincore_newsletter_nonce').val()
                    },
                    success: function(response) {
                        button.prop('disabled', false).text('Send to All Subscribers');
                        if (response.success) {
                            statusDiv.html('<div style="background: #d4edda; border: 1px solid #c3e6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #155724;">' + response.data.message + '</div>');
                            // Reload the page to show updated send history
                            setTimeout(function() { location.reload(); }, 2000);
                        } else {
                            statusDiv.html('<div style="background: #f8d7da; border: 1px solid #f5c6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #721c24;">' + response.data.message + '</div>');
                        }
                    },
                    error: function() {
                        button.prop('disabled', false).text('Send to All Subscribers');
                        statusDiv.html('<div style="background: #f8d7da; border: 1px solid #f5c6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #721c24;">An error occurred. Please try again.</div>');
                    }
                });
            });
            
            $('#captaincore-send-custom').on('click', function() {
                var button = $(this);
                var postId = button.data('post-id');
                var statusDiv = $('#captaincore-newsletter-status');
                var emailInput = $('#captaincore-custom-email');
                var email = emailInput.val().trim();
                
                if (!email) {
                    statusDiv.html('<div style="background: #f8d7da; border: 1px solid #f5c6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #721c24;">Please enter an email address.</div>');
                    return;
                }
                
                button.prop('disabled', true).text('Sending...');
                statusDiv.html('');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'captaincore_send_newsletter_preview',
                        post_id: postId,
                        send_to: 'custom',
                        email: email,
                        nonce: $('#captaincore_newsletter_nonce').val()
                    },
                    success: function(response) {
                        button.prop('disabled', false).text('Send');
                        if (response.success) {
                            statusDiv.html('<div style="background: #d4edda; border: 1px solid #c3e6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #155724;">' + response.data.message + '</div>');
                            emailInput.val('');
                        } else {
                            statusDiv.html('<div style="background: #f8d7da; border: 1px solid #f5c6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #721c24;">' + response.data.message + '</div>');
                        }
                    },
                    error: function() {
                        button.prop('disabled', false).text('Send');
                        statusDiv.html('<div style="background: #f8d7da; border: 1px solid #f5c6cb; padding: 8px; border-radius: 4px; font-size: 12px; color: #721c24;">An error occurred. Please try again.</div>');
                    }
                });
            });
        });
        </script>
        <?php
    }
}

/**
 * AJAX handler for sending newsletter preview/manual send
 */
function captaincore_send_newsletter_preview_ajax() {
    // Verify nonce
    if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'captaincore_newsletter_send' ) ) {
        wp_send_json_error( [ 'message' => 'Security check failed.' ] );
    }
    
    // Check permissions
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( [ 'message' => 'You do not have permission to perform this action.' ] );
    }
    
    $post_id = isset( $_POST['post_id'] ) ? intval( $_POST['post_id'] ) : 0;
    $send_to = isset( $_POST['send_to'] ) ? sanitize_text_field( $_POST['send_to'] ) : 'preview';
    
    if ( ! $post_id ) {
        wp_send_json_error( [ 'message' => 'Invalid post ID.' ] );
    }
    
    $post = get_post( $post_id );
    if ( ! $post || $post->post_type !== 'post' ) {
        wp_send_json_error( [ 'message' => 'Post not found.' ] );
    }
    
    if ( $send_to === 'preview' ) {
        // Send only to the current admin user
        $current_user = wp_get_current_user();
        \CaptainCore\Mailer::send_new_post_notification( $post_id, $current_user );
        wp_send_json_success( [ 'message' => 'Preview sent to ' . $current_user->user_email ] );
        
    } elseif ( $send_to === 'custom' ) {
        // Send to a custom email address
        $email = isset( $_POST['email'] ) ? sanitize_email( $_POST['email'] ) : '';
        
        if ( empty( $email ) || ! is_email( $email ) ) {
            wp_send_json_error( [ 'message' => 'Please enter a valid email address.' ] );
        }
        
        // Create a temporary user object for the mailer
        $temp_user = (object) [
            'user_email' => $email,
            'ID'         => 0,
        ];
        
        \CaptainCore\Mailer::send_new_post_notification( $post_id, $temp_user );
        wp_send_json_success( [ 'message' => 'Preview sent to ' . $email ] );
        
    } elseif ( $send_to === 'editors' ) {
        // Send to all editors for review
        $editors = get_users( [ 'role' => 'editor' ] );
        
        if ( empty( $editors ) ) {
            wp_send_json_error( [ 'message' => 'No editors found.' ] );
        }
        
        $emails = [];
        foreach ( $editors as $user ) {
            \CaptainCore\Mailer::send_new_post_notification( $post_id, $user, 'review' );
            $emails[] = $user->user_email;
        }
        
        // Save editor send history
        $editor_history = [
            'sent_at'         => current_time( 'mysql' ),
            'recipient_count' => count( $editors ),
            'emails'          => $emails,
        ];
        update_post_meta( $post_id, '_captaincore_newsletter_sent_editors', wp_json_encode( $editor_history ) );
        
        wp_send_json_success( [ 'message' => 'Preview sent to ' . count( $editors ) . ' editor(s): ' . implode( ', ', $emails ) ] );
        
    } elseif ( $send_to === 'all' ) {
        // Send to all subscribers
        $subscribers = get_users( [ 'role' => 'email_subscriber' ] );
        
        if ( empty( $subscribers ) ) {
            wp_send_json_error( [ 'message' => 'No subscribers found.' ] );
        }
        
        foreach ( $subscribers as $user ) {
            \CaptainCore\Mailer::send_new_post_notification( $post_id, $user );
        }
        
        // Update send history
        $send_history = [
            'sent_at'          => current_time( 'mysql' ),
            'recipient_count'  => count( $subscribers ),
            'manual'           => true,
        ];
        update_post_meta( $post_id, '_captaincore_newsletter_sent', wp_json_encode( $send_history ) );
        
        wp_send_json_success( [ 'message' => 'Newsletter sent to ' . count( $subscribers ) . ' subscriber(s).' ] );
    } else {
        wp_send_json_error( [ 'message' => 'Invalid send option.' ] );
    }
}
add_action( 'wp_ajax_captaincore_send_newsletter_preview', 'captaincore_send_newsletter_preview_ajax' );

/**
 * Newsletter panel for Minn Admin (statusRoute editor panel): the meta box's
 * status + manual sends, declaratively. Actions run the same Mailer paths as
 * the ajax handler above.
 */
function captaincore_newsletter_panel_status( $post_id ) {
    $post = get_post( $post_id );
    if ( ! $post || 'post' !== $post->post_type ) {
        return new WP_Error( 'not_a_post', 'Newsletter panel covers posts only.', [ 'status' => 404 ] );
    }
    $send_history   = get_post_meta( $post_id, '_captaincore_newsletter_sent', true );
    $editor_history = get_post_meta( $post_id, '_captaincore_newsletter_sent_editors', true );
    $subscribers    = count( get_users( [ 'role' => 'email_subscriber', 'fields' => 'ID' ] ) );
    $editors        = count( get_users( [ 'role' => 'editor', 'fields' => 'ID' ] ) );
    $current_user   = wp_get_current_user();
    $action_route   = "captaincore/v1/newsletter/{$post_id}/action";

    $sent = [];
    if ( ! empty( $send_history ) ) {
        $decoded = json_decode( $send_history, true );
        if ( is_array( $decoded ) && isset( $decoded['sent_at'] ) ) {
            $sent = [
                'date'  => date_i18n( 'M j, Y g:i a', strtotime( $decoded['sent_at'] ) ),
                'count' => (int) ( $decoded['recipient_count'] ?? 0 ),
            ];
        } else {
            // Legacy format: a bare timestamp string.
            $sent = [ 'date' => (string) $send_history, 'count' => 0 ];
        }
    }
    $review = [];
    if ( ! empty( $editor_history ) ) {
        $decoded = json_decode( $editor_history, true );
        if ( is_array( $decoded ) && isset( $decoded['sent_at'] ) ) {
            $review = [
                'date'  => date_i18n( 'M j, Y g:i a', strtotime( $decoded['sent_at'] ) ),
                'count' => (int) ( $decoded['recipient_count'] ?? 0 ),
            ];
        }
    }

    $rows = [
        $sent
            ? [ 'label' => 'Status', 'value' => 'Sent', 'tone' => 'green', 'hint' => trim( $sent['date'] . ( $sent['count'] ? " · {$sent['count']} emails" : '' ) ) ]
            : [ 'label' => 'Status', 'value' => 'Not sent', 'tone' => 'amber' ],
        [ 'label' => 'Subscribers', 'value' => (string) $subscribers ],
    ];
    if ( $review ) {
        $rows[] = [
            'label' => 'Editor review',
            'value' => $review['date'],
            'hint'  => $review['count'] . ' editor' . ( 1 === $review['count'] ? '' : 's' ),
        ];
    }

    $actions = [
        [
            'label' => 'Send preview to me',
            'route' => $action_route,
            'body'  => [ 'send_to' => 'preview' ],
            'hint'  => 'Sends to: ' . $current_user->user_email,
        ],
    ];
    if ( $editors ) {
        $actions[] = [
            'label' => "Send to editors ({$editors})",
            'route' => $action_route,
            'body'  => [ 'send_to' => 'editors' ],
            'hint'  => 'Send preview to editors for review.',
        ];
    }
    if ( $subscribers && 'publish' === $post->post_status ) {
        $actions[] = [
            'label'   => "Send to all subscribers ({$subscribers})",
            'route'   => $action_route,
            'body'    => [ 'send_to' => 'all' ],
            'confirm' => "This sends the newsletter immediately to all {$subscribers} subscribers and cannot be undone.",
            'danger'  => true,
        ];
    }
    $actions[] = [
        'label'  => 'Send to email',
        'route'  => $action_route,
        'body'   => [ 'send_to' => 'custom' ],
        'fields' => [ [ 'key' => 'email', 'label' => 'Email address', 'type' => 'email' ] ],
    ];

    if ( $sent ) {
        $summary = 'Sent ' . $sent['date'] . ( $sent['count'] ? " · {$sent['count']} emails" : '' );
        $tone    = 'green';
    } elseif ( $review ) {
        $summary = "Editor review sent · {$subscribers} subscribers";
        $tone    = 'amber';
    } else {
        $summary = "Not sent · {$subscribers} subscribers";
        $tone    = 'amber';
    }

    $status = [
        'summary' => $summary,
        'tone'    => $tone,
        'rows'    => $rows,
        'actions' => $actions,
    ];
    if ( ! $sent && 'publish' !== $post->post_status ) {
        $status['note'] = 'Publishing this post sends the newsletter to all subscribers automatically. Preview and editor sends are safe on drafts.';
    }
    return $status;
}

function captaincore_newsletter_panel_action( WP_REST_Request $request ) {
    $post_id = (int) $request['id'];
    $post    = get_post( $post_id );
    if ( ! $post || 'post' !== $post->post_type ) {
        return new WP_Error( 'not_a_post', 'Post not found.', [ 'status' => 404 ] );
    }
    $send_to = sanitize_text_field( $request['send_to'] ?? '' );

    if ( 'preview' === $send_to ) {
        $current_user = wp_get_current_user();
        \CaptainCore\Mailer::send_new_post_notification( $post_id, $current_user );
        $message = 'Preview sent to ' . $current_user->user_email;
    } elseif ( 'custom' === $send_to ) {
        $email = sanitize_email( $request['email'] ?? '' );
        if ( empty( $email ) || ! is_email( $email ) ) {
            return new WP_Error( 'bad_email', 'Please enter a valid email address.', [ 'status' => 400 ] );
        }
        $temp_user = (object) [ 'user_email' => $email, 'ID' => 0 ];
        \CaptainCore\Mailer::send_new_post_notification( $post_id, $temp_user );
        $message = 'Preview sent to ' . $email;
    } elseif ( 'editors' === $send_to ) {
        $editors = get_users( [ 'role' => 'editor' ] );
        if ( empty( $editors ) ) {
            return new WP_Error( 'no_editors', 'No editors found.', [ 'status' => 400 ] );
        }
        $emails = [];
        foreach ( $editors as $user ) {
            \CaptainCore\Mailer::send_new_post_notification( $post_id, $user, 'review' );
            $emails[] = $user->user_email;
        }
        update_post_meta( $post_id, '_captaincore_newsletter_sent_editors', wp_json_encode( [
            'sent_at'         => current_time( 'mysql' ),
            'recipient_count' => count( $editors ),
            'emails'          => $emails,
        ] ) );
        $message = 'Preview sent to ' . count( $editors ) . ' editor(s)';
    } elseif ( 'all' === $send_to ) {
        // The manual mass send stays publish-gated: mass-sending a draft would
        // also suppress the automatic on-publish send (the sent meta
        // short-circuits it).
        if ( 'publish' !== $post->post_status ) {
            return new WP_Error( 'not_published', 'Publish the post before sending to all subscribers.', [ 'status' => 400 ] );
        }
        $subscribers = get_users( [ 'role' => 'email_subscriber' ] );
        if ( empty( $subscribers ) ) {
            return new WP_Error( 'no_subscribers', 'No subscribers found.', [ 'status' => 400 ] );
        }
        foreach ( $subscribers as $user ) {
            \CaptainCore\Mailer::send_new_post_notification( $post_id, $user );
        }
        update_post_meta( $post_id, '_captaincore_newsletter_sent', wp_json_encode( [
            'sent_at'         => current_time( 'mysql' ),
            'recipient_count' => count( $subscribers ),
            'manual'          => true,
        ] ) );
        $message = 'Newsletter sent to ' . count( $subscribers ) . ' subscriber(s).';
    } else {
        return new WP_Error( 'bad_send_to', 'Invalid send option.', [ 'status' => 400 ] );
    }

    return [
        'message' => $message,
        'status'  => captaincore_newsletter_panel_status( $post_id ),
    ];
}

add_filter( 'minn_admin_editor_panels', function ( $panels ) {
    $panels['captaincore-newsletter'] = [
        'label'       => 'Newsletter',
        'sub'         => 'CaptainCore',
        'cap'         => 'manage_options',
        'statusRoute' => 'captaincore/v1/newsletter/{id}',
    ];
    return $panels;
} );

function captaincore_missive_func( WP_REST_Request $request ) {

	$key        = $request->get_header('X-Hook-Signature');
	
	if ( empty( $key ) ) {
		return "Bad Request";
	}

	$computed_signature = 'sha256=' . hash_hmac( "sha256", $request->get_body(), CAPTAINCORE_MISSIVE_API );
	if ( ! hash_equals( $computed_signature, $key ) ) {
		return "Bad Request";
	}

	$errors     = [];
	$missive    = json_decode( $request->get_body() );
	$subject    = empty( $missive->latest_message->subject ) ? $missive->message->subject : $missive->latest_message->subject;

	if ( $subject == "Email Health Check" ) {
		$message    = explode( " ", $missive->message->preview);
		if ( count( $message ) != 2 ) {
			return;
		}
		$site       = $message[0];
		$site_id    = is_string( $site ) ? explode( "-", $site )[0] : "";
		$token      = $message[1];

		// $site is interpolated into the CLI command — restrict to the expected
		// "<site_id>-<environment>" charset before use.
		if ( ! is_string( $site ) || ! preg_match( '/^[A-Za-z0-9_-]+$/', $site ) ) {
			return;
		}

		$site_check = CaptainCore\Sites::get( $site_id );

		if ( ! $site_check ) {
			return;
		}

		// Token must be a plain integer. (Previously `! (int) $token == $token`
		// mis-parsed as `(! (int) $token) == $token` and never guarded.)
		if ( ! is_numeric( $token ) || (string) (int) $token !== (string) $token ) {
			return;
		}
		$token = (int) $token;

		CaptainCore\Run::CLI( "email-health response $site $token received" );

		return;
	}

	if ( $subject == "Action is required to renew your SSL certificate" ) {
	$message_id = $missive->latest_message->id;
	$message    = CaptainCore\Remote\Missive::get( "messages/$message_id")->messages->body;

	// Kinsta used to name the domain in "TXT record for X in MyKinsta"; the
	// current email asks for an _acme-challenge CNAME to X.kinstavalidation.app.
	$text       = html_entity_decode( wp_strip_all_tags( $message ) );
	$domain     = "";
	if ( preg_match( '/TXT record for (\S+) in MyKinsta/', $text, $matches ) || preg_match( '/([a-z0-9.-]+)\.kinstavalidation\.app/i', $text, $matches ) ) {
		$domain = $matches[1];
	}
	$response   = ( new CaptainCore\Domains )->add_verification_record( $domain );

	CaptainCore\Remote\Missive::post( "posts", [ "posts" => [ 
		"conversation"  => $missive->conversation->id,
		"notification"  => [ "title" => "", "body" => "" ],
		"username"      => "CaptainCore Bot", 
		"username_icon" => "https://captaincore.io/logo.png",
		"markdown"      => $response
	] ] );

	return;
	}
}

/**
 * Returns the CLI token, auto-generating and storing one in wp_options if needed.
 * Backward compatible: if CAPTAINCORE_CLI_TOKEN is defined, that value is used.
 */
/**
 * Render Markdown for display.
 *
 * Some of these inputs are customer-writable (process-log descriptions, site
 * timeline entries) and the rendered HTML is injected into the dashboard, so
 * the result is filtered through wp_kses_post(). That keeps the formatting
 * these fields legitimately use - strong, code, lists, tables - while dropping
 * event-handler attributes, script elements and javascript: URLs.
 *
 * @param string $text   Markdown source.
 * @param bool   $inline Render as a single line instead of a block.
 * @param bool   $breaks Keep single line breaks, as typed in a textarea.
 * @return string
 */
function captaincore_markdown( $text, $inline = false, $trusted = false, $breaks = false ) {
	$parsedown = new \Parsedown();
	$parsedown->setBreaksEnabled( $breaks );

	// Safe mode escapes raw HTML in the source instead of passing it through.
	// wp_kses_post() below already made this safe on its own; safe mode is a
	// second, independent layer, so markup never reaches the filter and a kses
	// bypass alone is not enough. Default it ON, because almost everything here
	// is user or customer supplied - process log descriptions, audit findings
	// scraped off managed sites, account notes.
	//
	// $trusted is for operator-authored markdown that deliberately contains
	// HTML (api-docs.md ships inside the plugin and uses <strong>/<br>/<small>).
	// Never pass true for anything that reached us over the wire.
	if ( ! $trusted ) {
		$parsedown->setSafeMode( true );
	}

	$html = $inline
		? $parsedown->line( (string) $text )
		: $parsedown->text( (string) $text );
	return wp_kses_post( $html );
}

function captaincore_get_cli_token() {
	if ( defined( 'CAPTAINCORE_CLI_TOKEN' ) ) {
		return CAPTAINCORE_CLI_TOKEN;
	}
	$token = get_option( 'captaincore_cli_token' );
	if ( ! $token ) {
		$token = wp_generate_password( 64, false );
		update_option( 'captaincore_cli_token', $token, false );
	}
	return $token;
}

/**
 * Base URL of the CLI server the Manager dispatches jobs to.
 *
 * A CAPTAINCORE_CLI_ADDRESS constant in wp-config.php wins when defined. Otherwise the
 * value saved in the global configurations is used. `captaincore connect --server-url`
 * on the CLI server writes that value, and the Settings screen can edit it, so a
 * fresh install needs no wp-config edit.
 */
function captaincore_cli_address() {
	if ( defined( 'CAPTAINCORE_CLI_ADDRESS' ) && CAPTAINCORE_CLI_ADDRESS ) {
		return rtrim( CAPTAINCORE_CLI_ADDRESS, '/' );
	}
	$configurations = json_decode( get_site_option( 'captaincore_configurations' ) );
	if ( ! empty( $configurations->cli_address ) && is_string( $configurations->cli_address ) ) {
		return rtrim( $configurations->cli_address, '/' );
	}
	return '';
}

/**
 * Validate and persist a CLI server address into the global configurations.
 * Returns the saved address, or a WP_Error when the value is not an http(s) URL.
 */
function captaincore_save_cli_address( $address ) {
	$address = rtrim( trim( (string) $address ), '/' );
	if ( ! filter_var( $address, FILTER_VALIDATE_URL ) || ! in_array( wp_parse_url( $address, PHP_URL_SCHEME ), [ 'http', 'https' ], true ) ) {
		return new WP_Error( 'captaincore_bad_cli_address', 'cli_address must be an http(s) URL.', [ 'status' => 400 ] );
	}
	$configurations = json_decode( get_site_option( 'captaincore_configurations' ) );
	if ( empty( $configurations ) || ! is_object( $configurations ) ) {
		$configurations = (object) [];
	}
	if ( isset( $configurations->cli_address ) && $configurations->cli_address === $address ) {
		return $address;
	}
	$configurations->cli_address = $address;
	update_site_option( 'captaincore_configurations', json_encode( $configurations ) );
	( new CaptainCore\Configurations )->sync();
	return $address;
}

function captaincore_api_func( WP_REST_Request $request ) {

	$post = json_decode( file_get_contents( 'php://input' ) );

	// Validate token before processing any data. Use a strict, constant-time
	// comparison and require a string — a loose `!=` lets a JSON `true` value
	// type-juggle past the gate (true != "<token>" === false on PHP 7/8).
	if ( empty( $post ) || empty( $post->token ) || ! is_string( $post->token ) || ! hash_equals( (string) captaincore_get_cli_token(), $post->token ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 404 ] );
	}

	$archive       = empty( $post->archive ) ? "" : $post->archive;
	// A non-string command (a JSON `true`) would type-juggle past every loose
	// comparison in the ladder below at once - `true == 'site-delete'` is true -
	// firing every branch on a single request. Require a string up front.
	$command       = empty( $post->command ) || ! is_string( $post->command ) ? "" : $post->command;
	$environment   = empty( $post->environment ) ? "" : $post->environment;
	$storage       = empty( $post->storage ) ? "" : $post->storage;
	$visits        = empty( $post->visits ) ? "" : $post->visits;
	$email         = empty( $post->email ) ? "" : $post->email;
	$server        = empty( $post->server ) ? "" : $post->server;
	$core          = empty( $post->core ) ? "" : $post->core;
	$plugins       = empty( $post->plugins ) ? "" : $post->plugins;
	$themes        = empty( $post->themes ) ? "" : $post->themes;
	$users         = empty( $post->users ) ? "" : $post->users;
	$fathom        = empty( $post->fathom ) ? "" : $post->fathom;
	$home_url      = empty( $post->home_url ) ? "" : $post->home_url;
	$subsite_count = empty( $post->subsite_count ) ? "" : $post->subsite_count;
	$git_status    = empty( $post->git_status ) ? "" : trim( base64_decode( $post->git_status ) );
	$token_key     = empty( $post->token_key ) ? "" : $post->token_key;
	$data          = empty( $post->data ) ? "" : $post->data;
	$site_id       = empty( $post->site_id ) ? "" : $post->site_id;
	$user_id       = empty( $post->user_id ) ? "" : $post->user_id;
	$notes         = empty( $post->notes ) ? "" : $post->notes;
	$response      = "";

	// Error if site not valid
	$current_site = CaptainCore\Sites::get( $site_id );
	if ( empty( $current_site ) && $site_id != "" && $command !== "default-get" && $command !== "configuration-get" && $command !== "providers-list-raw" ) {
		return new WP_Error( 'command_invalid', "Invalid Command for $site_id", [ 'status' => 404 ] );
	}

	$site_name      = ! empty( $current_site ) ? $current_site->site : "";
	$domain_name    = ! empty( $current_site ) ? $current_site->name : "";
	$environment_id = ! empty( $site_id ) ? ( new CaptainCore\Site( $site_id ) )->fetch_environment_id( $environment ) : "";

	// Copy site
	if ( $command === 'copy' and $email ) {

		$site_source      = get_the_title( $post->site_source_id );
		$site_destination = get_the_title( $post->site_destination_id );
		$business_name    = get_field('business_name', 'option');

		// Send out completed email notice
        $subject = "$business_name - Copy site ($site_source) to ($site_destination) completed";
        $message = "Completed copying <strong>$site_source</strong> to <strong>$site_destination</strong>.";
        $url     = "http://$site_destination";

        \CaptainCore\Mailer::send_process_completed( $email, $subject, "Copy Completed", $site_destination, $message, $url );

		echo 'copy-site email sent';

	}

	// Production deploy to staging
	if ( $command === 'production-to-staging' and $email ) {

		$business_name = get_field('business_name', 'option');
		$domain_name   = get_the_title( $site_id );
		$db            = new CaptainCore\Site( $site_id );
		$site          = $db->get();
		$link          = $site->environments[1]["link"];

		// Send out completed email notice
        $subject = "$business_name - Deploy to Staging ($domain_name)";
        $message = "Deploy to staging completed for <strong>$domain_name</strong>.";

        \CaptainCore\Mailer::send_process_completed( $email, $subject, "Deploy Completed", "Staging Environment", $message, $link );

		echo 'production-to-staging email sent';

	}

	// Kinsta staging deploy to production
	if ( $command === 'staging-to-production' and $email ) {

		$business_name = get_field('business_name', 'option');
		$domain_name   = get_the_title( $site_id );
		$db            = new CaptainCore\Site( $site_id );
		$site          = $db->get();
		$link          = $site->environments[0]["link"];

		// Send out completed email notice
        $subject = "$business_name - Deploy to Production ($domain_name)";
        $message = "Deploy to production completed for <strong>$domain_name</strong>.";

        \CaptainCore\Mailer::send_process_completed( $email, $subject, "Deploy Completed", "Production Environment", $message, $link );

		echo 'staging-to-production email sent';

	}

	// Generate a new snapshot.
	if ( $command === 'snapshot-add' ) {

		// A snapshot with no size never reached storage (an older CLI recorded
		// one when the zip failed on a full disk). No record, no "ready" email.
		$snapshot_storage = (string) ( $post->data->storage ?? '' );
		if ( ! ctype_digit( $snapshot_storage ) || (int) $snapshot_storage <= 0 ) {
			return new WP_Error( 'snapshot_empty', 'Snapshot has no archive size, so it was not recorded.', [ 'status' => 400 ] );
		}

		$snapshot_check = ( new CaptainCore\Snapshots )->get( $post->data->snapshot_id );
		// Insert new snapshot
		if ( empty( $snapshot_check ) ) {
			( new CaptainCore\Snapshots )->insert( (array) $post->data );
		} else {
			// Update existing quicksave
			( new CaptainCore\Snapshots )->update( (array) $post->data, [ "snapshot_id" => $post->data->snapshot_id ] );
		}
	
		$response = [
			"response"  => "Snapshot added for $site_id",
			"snapshot" => $post->data,
		];

		// Send out snapshot email
		captaincore_download_snapshot_email( $post->data->snapshot_id );

	}

	// Send backup download notification email
	if ( $command === 'backup-download-notify' ) {
		\CaptainCore\Mailer::send_backup_download_ready(
			$post->data->email,
			$domain_name,
			$post->data->environment,
			$post->data->file_count,
			$post->data->timestamp,
			$post->data->download_url
		);
		$response = [ "response" => "Backup download notification sent" ];
	}

	// Store a fleet core-update probe/apply run (parent + per-site rows).
	if ( $command === 'core-update-run' && ! empty( $post->data ) ) {
		$payload  = json_decode( wp_json_encode( $post->data ), true );
		$stored   = \CaptainCore\CoreUpdateRun::store( is_array( $payload ) ? $payload : [] );
		$response = [
			'response' => 'Core update run stored',
			'run_id'   => $stored['run_id'],
			'inserted' => $stored['inserted'],
		];
	}

	// Send monitor alert notification email
	if ( $command === 'monitor-notify' ) {
		\CaptainCore\Mailer::send_monitor_alert(
			$post->data->email,
			$post->data->subject,
			$post->data->content
		);
		$response = [ "response" => "Monitor notification sent" ];
	}

	// Hosting configuration (CLI: `captaincore host apply`). host-config hands
	// the CLI the latest revision plus where it runs; host-config-applied
	// records the outcome on that revision.
	if ( $command === 'host-config' ) {
		if ( empty( $current_site ) || empty( $environment_id ) ) {
			return new WP_Error( 'site_required', 'host-config requires a site_id and environment.', [ 'status' => 400 ] );
		}
		$env    = CaptainCore\Environments::get( (int) $environment_id );
		$server = ( $env && (int) $env->server_id ) ? CaptainCore\Servers::get( (int) $env->server_id ) : null;
		if ( ! $server ) {
			return [ 'own_server' => false ];
		}
		$last    = CaptainCore\HostConfigs::latest( $env->environment_id );
		$config  = CaptainCore\HostConfigs::current( $env );
		$details = json_decode( (string) $env->details ) ?: new stdClass();
		return [
			'own_server' => true,
			'revision'   => $last ? (int) $last->revision : 0,
			'config'     => CaptainCore\HostConfigs::for_edge( $config ),
			'hostnames'  => CaptainCore\HostConfigs::hostnames( $config ),
			'primary'    => array_values( array_filter( $config['domains'], function ( $d ) { return ! empty( $d['primary'] ); } ) )[0]['name'] ?? '',
			'image'      => CaptainCore\HostConfigs::PHP_IMAGES[ $config['php']['version'] ] ?? '',
			'stack'      => CaptainCore\HostConfigs::stack( $env ),
			'container'  => (string) ( $details->container ?? '' ),
			'ip'         => (string) ( $details->container_ip ?? '' ),
			// The SSH login apply renames the container's user to (the site's slug).
			'ssh_user'   => CaptainCore\HostConfigs::login_name( ( CaptainCore\Sites::get( (int) $env->site_id ) ?: (object) [ 'site' => '' ] )->site ),
			'server'     => [ 'name' => $server->name, 'address' => $server->address, 'ssh_port' => (int) $server->ssh_port, 'ssh_user' => $server->ssh_user ],
		];
	}
	if ( $command === 'host-environments' ) {
		$targets = [];
		foreach ( CaptainCore\Servers::list_all() as $server ) {
			if ( ! empty( $post->server_id ) && (int) $post->server_id !== (int) $server->server_id ) {
				continue;
			}
			foreach ( CaptainCore\Servers::sites_on( (int) $server->server_id ) as $row ) {
				$targets[] = [ 'target' => $row->site . ( strtolower( $row->environment ) === 'production' ? '' : '-' . strtolower( $row->environment ) ), 'server' => $server->name ];
			}
		}
		return [ 'response' => 'ok', 'targets' => $targets ];
	}
	if ( $command === 'server-get' ) {
		$sv = CaptainCore\Servers::get( (int) ( $post->server_id ?? 0 ) );
		return $sv ? [ 'server_id' => (int) $sv->server_id, 'name' => $sv->name, 'address' => $sv->address, 'ssh_port' => (int) $sv->ssh_port, 'ssh_user' => $sv->ssh_user ]
			: new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	if ( $command === 'host-servers' ) {
		// Servers to check (`node health --all`): everything not retired.
		$out = [];
		foreach ( ( new CaptainCore\Servers )->all( 'server_id', 'ASC' ) as $sv ) {
			if ( ( $sv->status ?? '' ) === 'retired' ) {
				continue;
			}
			$out[] = [ 'server_id' => (int) $sv->server_id, 'name' => $sv->name, 'address' => $sv->address, 'ssh_port' => (int) $sv->ssh_port, 'ssh_user' => $sv->ssh_user ];
		}
		return $out;
	}
	if ( $command === 'hosting-health' ) {
		$sv = CaptainCore\Servers::get( (int) ( $post->server_id ?? 0 ) );
		if ( ! $sv ) {
			return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
		}
		return CaptainCore\HostingHealth::ingest( $sv, $post->report ?? null, substr( (string) ( $post->error ?? '' ), 0, 300 ) );
	}
	if ( $command === 'host-site-prepare' ) {
		if ( empty( $current_site ) ) {
			return new WP_Error( 'site_required', 'host-site-prepare requires a site_id.', [ 'status' => 400 ] );
		}
		$info = CaptainCore\HostConfigs::site_build_info( (int) $current_site->site_id, $environment ?: 'Production' );
		return is_wp_error( $info ) ? $info : [ 'response' => 'ok' ] + $info;
	}
	if ( $command === 'host-site-restored' ) {
		if ( empty( $current_site ) ) {
			return new WP_Error( 'site_required', 'host-site-restored requires a site_id.', [ 'status' => 400 ] );
		}
		$done = CaptainCore\HostConfigs::restored( (int) $current_site->site_id, $post->result ?? [], $environment ?: 'Production' );
		return is_wp_error( $done ) ? $done : [ 'response' => $done ];
	}
	if ( $command === 'host-site-removed' ) {
		if ( empty( $environment_id ) ) {
			return new WP_Error( 'site_required', 'host-site-removed requires a site_id and environment.', [ 'status' => 400 ] );
		}
		$parked = (string) ( $post->parked ?? '' );
		if ( ! preg_match( '/^[a-z0-9][a-z0-9-]*-removed-\d{8}$/', $parked ) ) {
			return new WP_Error( 'invalid', 'host-site-removed needs the parked container name.', [ 'status' => 400 ] );
		}
		$done = CaptainCore\HostConfigs::remove_environment( CaptainCore\Environments::get( (int) $environment_id ), $parked );
		return [ 'response' => 'Removed' ] + $done;
	}
	if ( $command === 'host-wordpress-installed' ) {
		if ( empty( $environment_id ) ) {
			return new WP_Error( 'site_required', 'host-wordpress-installed requires a site_id and environment.', [ 'status' => 400 ] );
		}
		$done = CaptainCore\HostConfigs::wordpress_installed( CaptainCore\Environments::get( (int) $environment_id ) );
		return is_wp_error( $done ) ? $done : [ 'response' => 'Recorded as a WordPress site' ] + $done;
	}
	if ( $command === 'host-staging-prepare' ) {
		if ( empty( $current_site ) ) {
			return new WP_Error( 'site_required', 'host-staging-prepare requires a site_id.', [ 'status' => 400 ] );
		}
		$prep = CaptainCore\HostConfigs::prepare_staging( (int) $current_site->site_id );
		return is_wp_error( $prep ) ? $prep : [ 'response' => 'ok' ] + $prep;
	}
	if ( $command === 'host-config-applied' ) {
		if ( empty( $environment_id ) ) {
			return new WP_Error( 'site_required', 'host-config-applied requires a site_id and environment.', [ 'status' => 400 ] );
		}
		$d  = is_object( $data ) ? $data : (object) [];
		$ok = CaptainCore\HostConfigs::record_apply( $environment_id, (int) ( $d->revision ?? 0 ), (string) ( $d->status ?? '' ), $d->result ?? null );
		// The container's SSH login as apply left it (renamed after the site, or
		// still `site` when that failed): the environment's username follows it.
		$login = (string) ( $d->result->ssh_user ?? '' );
		$env   = CaptainCore\Environments::get( (int) $environment_id );
		if ( $env && (int) $env->server_id > 0 && preg_match( '/^[a-z][a-z0-9-]{0,31}$/', $login ) && $login !== $env->username ) {
			( new CaptainCore\Environments )->update( [ 'username' => $login, 'updated_at' => current_time( 'mysql' ) ], [ 'environment_id' => (int) $environment_id ] );
			CaptainCore\ProcessLog::insert( 'SSH login renamed from ' . $env->username . ' to ' . $login . ' (' . $env->environment . ')', (int) $env->site_id );
		}
		return [ 'response' => $ok ? 'Recorded' : 'Revision not found' ];
	}

	// SSH keys (CLI: `captaincore ssh-keys deploy`). The CLI fetches the
	// managed lines for an environment on our servers (team keys + the own
	// keys of everyone with access to the site) or a Kinsta endpoint in scope
	// (PublicKeys::kinsta_users), writes them, and reports the
	// hash back so the Manager knows which environments are current.
	if ( $command === 'authorized-keys' ) {
		if ( empty( $current_site ) || empty( $environment_id ) ) {
			return new WP_Error( 'site_required', 'authorized-keys requires a site_id and environment.', [ 'status' => 400 ] );
		}
		$env     = CaptainCore\Environments::get( (int) $environment_id );
		$managed = CaptainCore\PublicKeys::managed( $env );
		$lines   = $managed ? CaptainCore\PublicKeys::lines_for( $env ) : [];
		// own_server is the CLI's go-ahead to write (named before Kinsta was in scope).
		$host    = $env && (int) $env->server_id > 0 ? 'captaincore' : 'kinsta';
		return [ 'own_server' => $managed, 'managed' => $managed, 'host' => $host, 'keys' => $lines, 'hash' => CaptainCore\PublicKeys::lines_hash( $lines ) ];
	}
	// Environments on our servers whose keys differ from what they should hold
	// (`ssh-keys deploy --stale`, after a change and from core's cron).
	if ( $command === 'authorized-keys-stale' ) {
		return [ 'targets' => CaptainCore\PublicKeys::stale_targets() ];
	}
	if ( $command === 'authorized-keys-deployed' ) {
		if ( empty( $environment_id ) ) {
			return new WP_Error( 'site_required', 'authorized-keys-deployed requires a site_id and environment.', [ 'status' => 400 ] );
		}
		$d  = is_object( $data ) ? $data : (object) [];
		$ok = CaptainCore\PublicKeys::record_deploy( $environment_id, $d->hash ?? '', $d->count ?? 0 );
		return [ 'response' => $ok ? 'Recorded' : 'Environment not found' ];
	}

	// Uptime state after every `monitor run`: the records still failing (monitor.json) and the
	// names the run checked. Keeps CaptainCore\MonitorIncidents current for agents; the
	// monitor emails above are unchanged.
	if ( $command === 'monitor-state' && ! empty( $post->data ) ) {
		// Bot protection must keep letting this server's checks through.
		CaptainCore\KinstaBots::remember_monitor( CaptainCore\GeoIP::client_ip() );
		$synced   = CaptainCore\MonitorIncidents::sync( $post->data->down ?? [], $post->data->checked ?? [] );
		$response = [ 'response' => 'Monitor state stored' ] + $synced;
	}

	// Uptime monitor auto-recovery, step 1 of 2 (CLI: `captaincore monitor recover`).
	// The CLI posts its PHP-FPM probe for a site that failed two monitor runs in a
	// row. The restart decision is made here, from the probe and the failure, so
	// the CLI cannot talk the Manager into a restart the evidence doesn't support.
	if ( $command === 'monitor-recovery-start' ) {
		if ( empty( $current_site ) ) {
			return new WP_Error( 'site_required', 'monitor-recovery-start requires a site_id.', [ 'status' => 400 ] );
		}
		$d       = is_object( $data ) ? $data : (object) [];
		$probe   = isset( $d->probe ) && is_object( $d->probe ) ? $d->probe : (object) [];
		$ssh_ok  = ! empty( $d->ssh_ok );
		$busy    = ( isset( $probe->busy_workers ) && is_numeric( $probe->busy_workers ) ) ? (int) $probe->busy_workers : null;
		$max     = ( isset( $probe->max_workers ) && is_numeric( $probe->max_workers ) && (int) $probe->max_workers > 0 ) ? (int) $probe->max_workers : null;
		$code    = substr( (string) ( $d->http_code ?? '' ), 0, 10 );
		$error   = substr( (string) ( $d->error ?? '' ), 0, 1000 );
		$env     = ! empty( $environment ) ? CaptainCore\Environments::display_name( $environment ) : 'Production';
		$attempt = max( 1, (int) ( $d->attempt ?? 1 ) );

		// Socket count at max, or an ondemand/dynamic pool that has spawned
		// every child. A static pool always has max children, so only its
		// socket count counts. See MonitorRecoveries::pool_saturated().
		$saturated = CaptainCore\MonitorRecoveries::pool_saturated( $ssh_ok, $probe );
		$bot_flood = CaptainCore\MonitorRecoveries::detect_bot_flood( $ssh_ok, $probe );
		$worker_conns_exhausted = $ssh_ok && $saturated && ! empty( $probe->error_worker_conns ) && (int) $probe->error_worker_conns > 0;
		// A restart only helps when PHP is not answering in time: a timeout, a
		// dropped connection or a gateway error (or an upstream 500 caused by
		// nginx worker_connections exhaustion). A normal 500, 403/404, DNS or
		// TLS failure gets recorded and emailed, never restarted.
		$restartable_failure = in_array( $code, [ '502', '503', '504' ], true )
			|| ( $code === '500' && $worker_conns_exhausted )
			|| ( in_array( $code, [ '', '0', '000' ], true ) && preg_match( '/timeout|timed out|deadline exceeded|\beof\b|connection reset|broken pipe/i', $error ) );

		$action = 'skipped';
		$reason = '';
		$operation_id = '';
		if ( ! empty( $d->dry_run ) ) {
			$reason = 'Dry run, no restart requested.';
		} elseif ( $current_site->provider !== 'kinsta' ) {
			$reason = 'Automatic PHP restart is only available on Kinsta (provider: ' . ( $current_site->provider ?: 'none' ) . ').';
		} elseif ( ! $restartable_failure ) {
			$reason = in_array( $code, [ '200', '301' ], true )
				? 'The site answered ' . $code . ' but the page was cut off before </html>, which a PHP restart does not fix.'
				: 'The failure (' . ( $code ?: '000' ) . ') is not one a PHP restart fixes.';
		} elseif ( $ssh_ok && ! $saturated ) {
			$reason = $max !== null && $busy !== null
				? 'The PHP pool was not saturated (' . CaptainCore\MonitorRecoveries::describe_workers( $busy, $max ) . ').'
				: 'The probe could not read the PHP pool, so a restart was not justified.';
		} elseif ( $recent = CaptainCore\MonitorRecoveries::recent_restart( (int) $site_id, (int) $environment_id ) ) {
			$reason = "PHP was already restarted at {$recent->created_at} UTC.";
		} else {
			$restart = \CaptainCore\Providers\Kinsta::restart_php( (int) $site_id, $env );
			if ( is_wp_error( $restart ) ) {
				$action = 'failed';
				$reason = $restart->get_error_message();
			} else {
				$action       = 'restarted';
				$operation_id = (string) $restart->operation_id;
				// Customers' settings card waits on it like on its own restarts.
				captaincore_kinsta_op_start( (int) $site_id, (object) [ 'environment' => $env, 'environment_id' => (int) $environment_id ], 'restart', $operation_id, [ 'log' => false ] );
				$reason       = $ssh_ok ? CaptainCore\MonitorRecoveries::describe_workers( $busy, $max ) . '.' : 'SSH could not reach the site.';
				if ( $bot_flood ) {
					$reason .= ' ' . $bot_flood['summary'] . '.';
				}
			}
		}

		if ( $bot_flood && $action !== 'restarted' ) {
			$reason .= ' ' . $bot_flood['summary'] . '.';
		}

		$now   = date( 'Y-m-d H:i:s' );
		$row   = [
			'site_id'          => (int) $site_id,
			'environment_id'   => (int) $environment_id,
			'environment'      => $env,
			'url'              => substr( (string) ( $d->url ?? '' ), 0, 255 ),
			'http_code'        => $code,
			'error'            => $error,
			'failed_checks'    => (int) ( $d->failed_checks ?? 0 ),
			'attempt'          => $attempt,
			'ssh_ok'           => $ssh_ok ? 1 : 0,
			'saturated'        => $saturated ? 1 : 0,
			'busy_workers'     => $busy,
			'max_workers'      => $max,
			'probe'            => wp_json_encode( $probe ),
			'action'           => $action,
			'reason'           => substr( $reason, 0, 255 ),
			'operation_id'     => $operation_id,
			'operation_status' => $action === 'restarted' ? '202' : '',
			'outcome'          => $action === 'restarted' ? 'pending' : 'not_attempted',
			'created_at'       => $now,
			'updated_at'       => $now,
			'completed_at'     => $action === 'restarted' ? null : $now,
		];
		$recovery_id = CaptainCore\MonitorRecoveries::insert( $row );

		// A restart is reported once the CLI has re-checked the site (finish).
		// Anything else is final now.
		if ( $action !== 'restarted' && empty( $d->dry_run ) ) {
			$recovery = CaptainCore\MonitorRecoveries::get( $recovery_id );
			\CaptainCore\Mailer::send_monitor_recovery_alert( $recovery, $current_site->name, $d->email ?? '' );
			CaptainCore\MonitorRecoveries::update( [ 'notified_at' => date( 'Y-m-d H:i:s' ) ], [ 'monitor_recovery_id' => $recovery_id ] );
			$verb = $action === 'failed' ? 'tried to restart PHP, but the restart was not accepted' : 'checked PHP and did not restart it';
			CaptainCore\ProcessLog::insert( "Uptime monitor {$verb} after {$row['failed_checks']} failed checks ({$env}). {$reason}", (int) $site_id, 0 );
		}

		$response = [
			"monitor_recovery_id" => $recovery_id,
			"action"              => $action,
			"reason"              => $reason,
			"operation_id"        => $operation_id,
			"saturated"           => $saturated,
			"bot_flood"           => $bot_flood,
		];
	}

	// Uptime monitor auto-recovery, step 2 of 2: the CLI re-checked the site after
	// the restart. Record the outcome, email it and note it on the site timeline.
	if ( $command === 'monitor-recovery-finish' ) {
		$d           = is_object( $data ) ? $data : (object) [];
		$recovery_id = (int) ( $d->monitor_recovery_id ?? 0 );
		$recovery    = $recovery_id ? CaptainCore\MonitorRecoveries::get( $recovery_id ) : null;
		if ( empty( $recovery ) || empty( $current_site ) || (int) $recovery->site_id !== (int) $site_id ) {
			return new WP_Error( 'recovery_not_found', 'Unknown monitor recovery for this site.', [ 'status' => 404 ] );
		}
		if ( ! empty( $recovery->completed_at ) ) {
			// Already reported; a retried request must not send a second email.
			return [ "monitor_recovery_id" => $recovery_id, "outcome" => $recovery->outcome, "already_finished" => true ];
		}
		$restored  = ! empty( $d->restored );
		$op_status = ! empty( $recovery->operation_id ) ? \CaptainCore\Providers\Kinsta::operation_status( (int) $site_id, $recovery->operation_id ) : '';
		$now       = date( 'Y-m-d H:i:s' );
		CaptainCore\MonitorRecoveries::update( [
			'outcome'          => $restored ? 'restored' : 'still_down',
			'after_http_code'  => substr( (string) ( $d->after_http_code ?? '' ), 0, 10 ),
			'after_error'      => substr( (string) ( $d->after_error ?? '' ), 0, 1000 ),
			'operation_status' => $op_status !== '' ? $op_status : $recovery->operation_status,
			'updated_at'       => $now,
			'completed_at'     => $now,
			'notified_at'      => $now,
		], [ 'monitor_recovery_id' => $recovery_id ] );
		$recovery = CaptainCore\MonitorRecoveries::get( $recovery_id );
		\CaptainCore\Mailer::send_monitor_recovery_alert( $recovery, $current_site->name, $d->email ?? '' );
		$workers = $recovery->ssh_ok ? CaptainCore\MonitorRecoveries::describe_workers( $recovery->busy_workers, $recovery->max_workers ) : "SSH could not reach the site";
		$result  = $restored ? 'The site is answering again.' : 'The site was still down afterwards.';
		$finish_probe = ! empty( $recovery->probe ) ? json_decode( $recovery->probe ) : null;
		$finish_flood = CaptainCore\MonitorRecoveries::detect_bot_flood( ! empty( $recovery->ssh_ok ), $finish_probe );
		$flood_note   = $finish_flood ? ' ' . $finish_flood['summary'] . '.' : '';
		CaptainCore\ProcessLog::insert( "Uptime monitor restarted PHP after {$recovery->failed_checks} failed checks ({$recovery->environment}, {$workers}). {$result}{$flood_note}", (int) $site_id, 0 );
		$response = [ "monitor_recovery_id" => $recovery_id, "outcome" => $recovery->outcome, "operation_status" => $recovery->operation_status ];
	}

	// Record malware findings as security signals. A finding reported every
	// night by the same scanner updates its row (last_seen, seen_count). New
	// tier-1 rows are priority (on the attention list before review) and are
	// emailed only when security alert emails are turned on.
	if ( $command === 'malware-alert' ) {
		$site_name       = $current_site->name ?? ( $post->data->site_name ?? 'Unknown' );
		$alert_env       = $post->data->environment ?? 'Production';
		$alert_env_id    = (int) ( ! empty( $site_id ) ? ( new CaptainCore\Site( $site_id ) )->fetch_environment_id( $alert_env ) : 0 );
		$recorded        = CaptainCore\MalwareFindings::record(
			(int) $site_id,
			$alert_env_id,
			$alert_env,
			$post->data->source ?? 'wordfence',
			$post->data->findings ?? []
		);
		// Tier 1 is priority now; tier 2 waits for the daily review (MalwareFindings::is_priority).
		$alert_source = $post->data->source ?? 'wordfence';
		$tier1        = [];
		foreach ( $recorded['new'] as $f ) {
			if ( CaptainCore\MalwareFindings::is_priority( $alert_source, $f->signature_id ?? '', $f->severity ?? '' ) ) {
				$tier1[] = $f;
			}
		}
		if ( ! empty( $tier1 ) && CaptainCore\MalwareFindings::security_emails_enabled() ) {
			\CaptainCore\Mailer::send_malware_alert(
				$site_name,
				$alert_env,
				$post->data->home_url ?? '',
				$tier1,
				$alert_source
			);
			CaptainCore\MalwareFindings::mark_emailed( array_map( function ( $f ) { return $f->malware_finding_id ?? 0; }, $tier1 ) );
		}
		$emailed  = CaptainCore\MalwareFindings::security_emails_enabled() ? count( $tier1 ) : 0;
		$response = [
			"response" => $emailed ? "Malware alert sent" : "Malware findings recorded, no alert sent",
			"new"      => count( $recorded['new'] ),
			"priority" => count( $tier1 ),
			"emailed"  => $emailed,
			"known"    => $recorded['known'],
			"reopened" => $recorded['reopened'],
		];
	}

	// Record new scripts and stylesheets a capture found on a page as security signals
	// (source "capture"). The asset URL is the path, so a benign verdict sticks for it.
	if ( $command === 'capture-alert' ) {
		$site_name   = $current_site->name ?? ( $post->data->site_name ?? 'Unknown' );
		$capture_env = $post->data->environment ?? 'Production';
		$capture_env_id = (int) ( ! empty( $site_id ) ? ( new CaptainCore\Site( $site_id ) )->fetch_environment_id( $capture_env ) : 0 );
		$signals     = [];
		foreach ( (array) ( $post->data->findings ?? [] ) as $f ) {
			$f     = (object) $f;
			$asset = (string) ( ! empty( $f->src ) ? $f->src : ( $f->label ?? '' ) );
			if ( $asset === '' ) {
				continue;
			}
			$signals[] = (object) [
				'filename'              => $asset,
				'signature_id'          => 'capture-new-asset',
				'signature_name'        => ! empty( $f->sig_name ) ? $f->sig_name : 'New script or stylesheet on a page',
				'signature_description' => 'Appeared on ' . ( $f->page ?? '/' ) . ' since the previous capture.',
				'matched_text'          => (string) ( $f->label ?? '' ),
				'severity'              => (string) ( $f->severity ?? 'warning' ),
				'content_hash'          => hash( 'sha256', $asset ),
			];
		}
		$recorded = CaptainCore\MalwareFindings::record( (int) $site_id, $capture_env_id, $capture_env, 'capture', $signals );
		if ( ! empty( $recorded['new'] ) && CaptainCore\MalwareFindings::security_emails_enabled() ) {
			\CaptainCore\Mailer::send_capture_alert( $site_name, $capture_env, $post->data->home_url ?? '', $post->data->findings ?? [] );
		}
		$response = [ "response" => "Capture findings recorded", "new" => count( $recorded['new'] ), "known" => $recorded['known'] ];
	}

	// Load Token Key
	if ( $command === 'token' and isset( $token_key ) ) {
		( new CaptainCore\Sites )->update( [ "token" => $token_key ], [ "site_id" => $site_id ] );
		echo "Adding token key. \n";
	}

	// Update Fathom
	if ( $command === 'update-fathom' and ! empty( $post->data ) ) {
		
		$current_environment = ( new CaptainCore\Environments )->get( $post->data->environment_id );
		$environment         = strtolower( $current_environment->environment );
		$details             = ( isset( $current_environment->details ) ? json_decode( $current_environment->details ) : (object) [] );
		$details->fathom     = $post->data->fathom;
		( new CaptainCore\Environments )->update( [ 
			 "details"    => json_encode( $details ),
			], [ "environment_id" => $post->data->environment_id ] );

		$response = [
			"response"        => "Completed update-fathom for $site_id",
			"environment"     => $post->data,
		];

	}

	if ( $command === 'update-site' and ! empty( $post->data ) ) {

		$current_site = ( new CaptainCore\Sites )->get( $post->data->site_id );

		// Merge incoming details with existing to preserve server-side flags (e.g., removed, last_remote_sync_at).
		// Explicit null values remove the key so the CLI can clear transient flags like connection_errors.
		if ( isset( $post->data->details ) ) {
			$existing_details = isset( $current_site->details ) ? json_decode( $current_site->details ) : (object) [];
			if ( ! is_object( $existing_details ) ) {
				$existing_details = (object) [];
			}
			$incoming_details = json_decode( $post->data->details );
			if ( is_object( $incoming_details ) ) {
				$manager_owned = [ 'last_remote_sync_at' ];
				foreach ( get_object_vars( $incoming_details ) as $key => $value ) {
					if ( in_array( $key, $manager_owned, true ) && isset( $existing_details->$key ) ) {
						continue;
					}
					if ( $value === null ) {
						unset( $existing_details->$key );
						continue;
					}
					$existing_details->$key = $value;
				}
			}
			$post->data->details = json_encode( $existing_details );
		}

		( new CaptainCore\Sites )->update( (array) $post->data, [ "site_id" => $post->data->site_id ] );

		$response = [
			"response" => "Completed update-site for $site_id",
			"site"     => $post->data,
		];

	}


	if ( $command === 'update-environment' and ! empty( $post->data ) ) {

		$current_environment = ( new CaptainCore\Environments )->get( $post->data->environment_id );

		// Merge incoming details with existing to preserve server-side keys (audit_summary, screenshot_base, network)
		$details = isset( $current_environment->details ) ? json_decode( $current_environment->details ) : (object) [];
		$keys_live_before = $details->ssh_keys_live ?? '';
		if ( isset( $post->data->details ) ) {
			$incoming_details = json_decode( $post->data->details );
			if ( $incoming_details ) {
				foreach ( $incoming_details as $key => $value ) {
					// Hosting keys the Manager owns (container, address, plain or
					// WordPress, admin): the CLI's cached copy can be older.
					if ( in_array( $key, CaptainCore\HostConfigs::MANAGER_DETAILS, true ) && isset( $details->$key ) ) {
						continue;
					}
					// The Manager works these out itself (EmailRoute, FathomSync, in sync-data).
					if ( $key === 'email_route' || $key === 'email_route_changes' || $key === 'email_route_at' || $key === 'fathom_state' || $key === 'fathom_repaired_at' ) {
						continue;
					}
					// Manager owns `fathom`; a stale CLI SQLite copy must never overwrite it.
					if ( $key === 'fathom' && isset( $details->fathom ) ) {
						continue;
					}
					$details->$key = $value;
				}
			}
		}
		$details = CaptainCore\PublicKeys::note_live( $details, $keys_live_before );

		// Ensure screenshot_base is up to date with latest capture
		$capture = CaptainCore\Captures::latest_capture( [ "site_id" => $site_id, "environment_id" => $post->data->environment_id ] );
		if ( ! empty( $capture ) ) {
			$created_at       = strtotime( $capture->created_at );
			$git_commit_short = substr( $capture->git_commit, 0, 7 );
			$details->screenshot_base = "{$created_at}_{$git_commit_short}";
			$post->data->screenshot = true;
		}

		$post->data->details = json_encode( $details );

		( new CaptainCore\Environments )->update( (array) $post->data, [ "environment_id" => $post->data->environment_id ] );

		// Rebuild the cache for this site so listings match details
		CaptainCore\Sites::update_environments_cache( $site_id );
		
		// Mark Site as updated
		( new CaptainCore\Sites )->update( [ "updated_at" => $post->data->updated_at ?? date( "Y-m-d H:i:s" ) ], [ "site_id" => $site_id ] );

		$response = [
			"response"        => "Completed update-environment for $site_id",
			"environment"     => $post->data,
		];

	}

	// Reconcile a site's environments with its hosting provider (two-strike safe prune for missing non-Production envs).
	if ( $command === 'reconcile-environment' and ! empty( $post->site_id ) ) {
		$target_env = isset( $post->data->environment ) ? sanitize_text_field( (string) $post->data->environment ) : '';
		$result     = ( new CaptainCore\Site( (int) $post->site_id ) )->remote_sync( false, true );

		$removed = false;
		if ( $target_env !== '' && ! empty( $result['removed'] ) ) {
			foreach ( $result['removed'] as $r ) {
				if ( strcasecmp( $r, $target_env ) === 0 ) {
					$removed = true;
					break;
				}
			}
		}

		$marked_missing = false;
		if ( $target_env !== '' && ! empty( $result['marked_missing'] ) ) {
			foreach ( $result['marked_missing'] as $m ) {
				if ( strcasecmp( $m, $target_env ) === 0 ) {
					$marked_missing = true;
					break;
				}
			}
		}

		$response = [
			'status'         => $result['status'] ?? 'error',
			'message'        => $result['message'] ?? '',
			'removed'        => $removed,
			'marked_missing' => $marked_missing,
			'removed_envs'   => $result['removed'] ?? [],
			'warnings'       => $result['warnings'] ?? [],
		];
	}

	// Sync site data
	if ( $command === 'sync-data' and ! empty( $post->data ) ) {
		
		$current_environment = ( new CaptainCore\Environments )->get( $post->data->environment_id );
		$environment_name    = strtolower( $current_environment->environment );

		// Merge incoming details with existing to preserve server-side keys (audit_summary, screenshot_base, network)
		$details = isset( $current_environment->details ) ? json_decode( $current_environment->details ) : (object) [];
		$keys_live_before = $details->ssh_keys_live ?? '';
		if ( isset( $post->data->details ) ) {
			$incoming_details = json_decode( $post->data->details );
			if ( $incoming_details ) {
				foreach ( $incoming_details as $key => $value ) {
					// Hosting keys the Manager owns (container, address, plain or
					// WordPress, admin): the CLI's cached copy can be older.
					if ( in_array( $key, CaptainCore\HostConfigs::MANAGER_DETAILS, true ) && isset( $details->$key ) ) {
						continue;
					}
					// The Manager works these out itself (EmailRoute, FathomSync, in sync-data).
					if ( $key === 'email_route' || $key === 'email_route_changes' || $key === 'email_route_at' || $key === 'fathom_state' || $key === 'fathom_repaired_at' ) {
						continue;
					}
					// Manager owns `fathom`; a stale CLI SQLite copy must never overwrite it.
					if ( $key === 'fathom' && isset( $details->fathom ) ) {
						continue;
					}
					$details->$key = $value;
				}
			}
		}
		$details = CaptainCore\PublicKeys::note_live( $details, $keys_live_before );
		// A successful SSH/WP sync proves the environment exists — clear any prior missing-from-provider mark.
		unset( $details->provider_missing_since );

		// How this environment sends email, from the `email` probe: the route,
		// what changed since the last sync, and (production, below) signals.
		$email_prev  = $details->email_route ?? null;
		$email_route = null;
		if ( ! empty( $incoming_details->email ) ) {
			$email_route = CaptainCore\EmailRoute::classify( $incoming_details->email, $post->data->home_url ?? ( $current_environment->home_url ?? '' ) );
			if ( $email_route ) {
				$details->email_route_changes = CaptainCore\EmailRoute::changes( $email_prev, $email_route, $details->email_route_changes ?? [] );
				$details->email_route         = $email_route;
				$details->email_route_at      = time();
			}
		}

		// Fathom tracking option drift detection (from `fathom_live` in fetch-site-data).
		// Auto-repairs empty/missing production codes and staging leaks; opens a signal on
		// non-empty mismatches or persistent repair failures.
		$fathom_eval = null;
		if ( isset( $incoming_details ) && property_exists( $incoming_details, 'fathom_live' ) ) {
			$prev_fathom_state = (string) ( $details->fathom_state ?? '' );
			$fathom_eval       = CaptainCore\FathomSync::evaluate(
				(string) $current_environment->environment,
				$details->fathom ?? null,
				$incoming_details->fathom_live,
				$incoming_details->mu_plugins ?? null,
				$prev_fathom_state
			);
			$details->fathom_state = $fathom_eval['state'];
			if ( $fathom_eval['repair'] !== null ) {
				$details->fathom_repaired_at = time();
			}
		}

		$capture = CaptainCore\Captures::latest_capture( [ "site_id" => $site_id, "environment_id" => $post->data->environment_id ] );
		if ( ! empty( $capture ) ) {
			$created_at       = strtotime( $capture->created_at );
			$git_commit_short = substr( $capture->git_commit, 0, 7 );
			$details->screenshot_base = "{$created_at}_{$git_commit_short}";
			$post->data->screenshot = true;
		}

		// Cache audit coverage summary so the Info tab can display it without an extra round trip.
		// Hashes only change during sync-data, so this is the right moment to recompute.
		$details->audit_summary = CaptainCore\SiteAuditCoverage::summarize(
			$post->data->plugins ?? null,
			$post->data->themes  ?? null,
			$details
		);

		$post->data->details = json_encode( $details );

		// Update the specific environment record
		( new CaptainCore\Environments )->update( (array) $post->data, [ "environment_id" => $post->data->environment_id ] );

		// Rebuild the cache for this site using the central method
		CaptainCore\Sites::update_environments_cache( $site_id );

		// Multisite / WP Freighter shape, for this site and every site on the
		// same SSH endpoint (a host and its tenants), cached on site details.
		CaptainCore\Network::refresh( $site_id );

		// A Freighter host's sync also creates site records for new tenants
		// and keeps existing tenants on the host's connection. A no-op for
		// every other site.
		if ( $current_environment->environment === 'Production' ) {
			CaptainCore\Network::provision( $site_id );
		}

		$current_site = CaptainCore\Sites::get( $site_id );
		$details      = json_decode( $current_site->details );

		// Core checksum, default role and registration checks report a state on every sync, so
		// they are synced as security signals: a failing check opens (or keeps open) its row, a
		// passing one resolves it. Emails go out only when security alert emails are turned on.
		$env_after       = ( new CaptainCore\Environments )->get( $post->data->environment_id );
		$env_details     = isset( $env_after->details ) ? json_decode( $env_after->details ) : (object) [];
		$checksum_status = isset( $env_details->core_checksum_details->status ) ? $env_details->core_checksum_details->status : null;
		$is_production   = $current_environment->environment === 'Production';
		$signal_env      = $current_environment->environment;
		$signal_env_id   = (int) $post->data->environment_id;
		$home_url        = $post->data->home_url ?? '';
		$emails_on       = CaptainCore\MalwareFindings::security_emails_enabled();

		if ( $is_production && $checksum_status !== null ) {
			$core_version = (string) ( $env_after->core ?? '' );
			$checksum     = [];
			$modified     = array_values( array_map( 'strval', (array) ( $env_details->core_checksum_details->modified ?? [] ) ) );
			$extra        = array_values( array_map( 'strval', (array) ( $env_details->core_checksum_details->extra ?? [] ) ) );
			if ( $checksum_status === 'fail' && ( $modified || $extra ) ) {
				// One row per environment, the way the old email went out once per site. The hash
				// covers the version and both file lists, so a benign verdict sticks until either changes.
				sort( $modified );
				sort( $extra );
				$listing    = ( $modified ? 'Modified: ' . implode( ', ', $modified ) : '' ) . ( $modified && $extra ? "\n" : '' ) . ( $extra ? 'Not part of WordPress: ' . implode( ', ', $extra ) : '' );
				$checksum[] = (object) [
					'filename'              => 'wp-core',
					'signature_id'          => 'core-checksum-failed',
					'signature_name'        => 'WordPress core checksum failed',
					'signature_description' => count( $modified ) . ' modified and ' . count( $extra ) . " unexpected file(s) against the wordpress.org checksums for WordPress {$core_version}.\n{$listing}",
					'matched_text'          => $listing,
					'severity'              => $modified ? 'high' : 'medium',
					'content_hash'          => hash( 'sha256', $core_version . '|' . implode( ',', $modified ) . '|' . implode( ',', $extra ) ),
				];
			}
			$synced = CaptainCore\MalwareFindings::sync_state( (int) $site_id, $signal_env_id, $signal_env, 'core-checksum', $checksum );
			if ( $synced['new'] && $modified && $emails_on ) {
				CaptainCore\Mailer::send_checksum_alert( $current_site->name, ucfirst( $environment_name ), $home_url, $env_details->core_checksum_details );
			}
		}

		// Plugin checksum data is persisted above via the jsonDetailKeys merge.
		// Email alerts are intentionally disabled during dry-run: the fleet is first
		// reviewed via the Security > Plugin Checksums UI tab and the
		// /plugin-checksum-failures REST endpoint. Once operator-customized plugins
		// (PHP 8 compat patches on abandoned plugins etc) are allowlisted or forked,
		// the alert call below can be re-enabled to mirror the core checksum flow.
		//
		// CaptainCore\Mailer::send_plugin_checksum_alert( $current_site->name, ucfirst( $environment_name ), $home_url, $env_details->plugin_checksum_details );

		// Risky role settings: default role administrator, or open registration with a role
		// above subscriber (critical when that role is administrator, since anyone can sign up).
		$default_role = isset( $env_details->default_role ) ? $env_details->default_role : null;
		$registration = isset( $env_details->registration ) ? $env_details->registration : '0';
		if ( $is_production && $default_role !== null ) {
			$config = [];
			if ( $default_role === 'administrator' ) {
				$config[] = (object) [
					'filename'              => 'db:option/default_role',
					'signature_id'          => 'config-default-role-administrator',
					'signature_name'        => 'Default role is Administrator',
					'signature_description' => 'New users are created as administrators.',
					'matched_text'          => "default_role={$default_role}, users_can_register={$registration}",
					'severity'              => $registration === '1' ? 'critical' : 'high',
					'content_hash'          => hash( 'sha256', "{$default_role}|{$registration}" ),
				];
			}
			if ( $registration === '1' && $default_role !== 'subscriber' && $default_role !== 'administrator' ) {
				$config[] = (object) [
					'filename'              => 'db:option/users_can_register',
					'signature_id'          => 'config-open-registration-elevated',
					'signature_name'        => 'Open registration with an elevated role',
					'signature_description' => "Anyone can register, and new accounts get the {$default_role} role.",
					'matched_text'          => "default_role={$default_role}, users_can_register={$registration}",
					'severity'              => 'high',
					'content_hash'          => hash( 'sha256', "{$default_role}|{$registration}" ),
				];
			}
			$synced = CaptainCore\MalwareFindings::sync_state( (int) $site_id, $signal_env_id, $signal_env, 'config', $config );
			if ( $emails_on ) {
				foreach ( $synced['new'] as $f ) {
					if ( $f->signature_id === 'config-default-role-administrator' ) {
						CaptainCore\Mailer::send_default_role_alert( $current_site->name, ucfirst( $environment_name ), $home_url, $default_role );
					} else {
						CaptainCore\Mailer::send_registration_role_alert( $current_site->name, ucfirst( $environment_name ), $home_url, $default_role );
					}
				}
			}
		}

		// Email: leaving our Mailgun (priority) or another change, and the
		// route's current issues. See EmailRoute::signals().
		if ( $is_production && $email_route ) {
			CaptainCore\EmailRoute::signals( (int) $site_id, $signal_env_id, $signal_env, $email_prev, $email_route );
		}

		// Premium plugin licenses, as the site stored them (see the licenses probe in
		// fetch-site-data). A failing license is a state, synced like the checks above.
		$licenses = isset( $env_details->licenses ) && is_array( $env_details->licenses ) ? $env_details->licenses : null;
		if ( $is_production && $licenses !== null ) {
			CaptainCore\MalwareFindings::sync_state( (int) $site_id, $signal_env_id, $signal_env, 'license', CaptainCore\Licenses::to_findings( $licenses ) );
		}

		if ( $fathom_eval !== null ) {
			CaptainCore\MalwareFindings::sync_state( (int) $site_id, $signal_env_id, $signal_env, 'fathom', $fathom_eval['findings'] );
		}

		// A new site address breaks licenses tied to the old one (a development site going
		// live, a migration). The change is an event: one row per environment that stays
		// open until someone re-checks the licenses and resolves it.
		$previous_home = (string) ( $current_environment->home_url ?? '' );
		if ( $is_production && $previous_home !== '' && $home_url !== '' && CaptainCore\Licenses::address( $previous_home ) !== CaptainCore\Licenses::address( $home_url ) ) {
			CaptainCore\MalwareFindings::record( (int) $site_id, $signal_env_id, $signal_env, 'domain-change', [ CaptainCore\Licenses::domain_change_finding( $previous_home, $home_url, $licenses ?? [] ) ] );
		}

		unset( $details->connection_errors );

		if ( $current_environment->environment == "Production" ) {
			$details->core     = $post->data->core ?? '';
			$details->subsites = $post->data->subsite_count ?? '';
		}

		// An unmapped WP Freighter tenant reports its host's URL as home (it
		// has none of its own), so it keeps the name it was given instead of
		// taking the host's domain.
		$incoming_freighter = json_decode( $post->data->details ?? '' )->freighter ?? null;
		$unmapped_tenant    = $incoming_freighter && ( $incoming_freighter->role ?? '' ) === 'tenant'
			&& untrailingslashit( (string) ( $incoming_freighter->main_url ?? '' ) ) === untrailingslashit( (string) ( $post->data->home_url ?? '' ) );
		if ( ! empty( $post->data->home_url ) && $current_environment->environment == "Production" && ! $unmapped_tenant ) {
			$details->home_url = $post->data->home_url;
			$home_url = str_replace( [ "http://www.", "https://www.", "http://", "https://", "www." ], "", $post->data->home_url );
			$current_site->name = $home_url;
		}

		// Mark Site as updated and save the compiled details
		CaptainCore\Sites::update( [ 
			"name"       => $current_site->name,
			"updated_at" => $post->data->updated_at,
			"details"    => json_encode( $details )
		], [ "site_id" => $site_id ] );

		$response = [
			"response"        => "Completed sync-data and cached environments for $site_id",
			"environment"     => $post->data,
		];
		if ( $fathom_eval !== null && $fathom_eval['repair'] !== null ) {
			$response['fathom_repair'] = $fathom_eval['repair'];
		}
	}

	// Store a user-session / privilege snapshot + run delta change-detection (Phase 2).
	// Payload is produced by the CLI session-signal collector (efficient: admin-scoped, cost
	// independent of total user count). Summary columns are extracted for fast querying; the
	// full collector JSON is retained in `payload`. Detection compares this snapshot to the
	// previous one for the same environment and records any anomalies on the row + timeline.
	if ( $command === 'session-snapshot' and ! empty( $post->data ) ) {

		// data may arrive as a JSON object or a JSON-encoded string; normalize to object.
		$signal = is_string( $post->data ) ? json_decode( $post->data ) : $post->data;

		if ( empty( $signal ) || ! is_object( $signal ) ) {
			return new WP_Error( 'session_snapshot_invalid', 'Invalid session-snapshot payload', [ 'status' => 400 ] );
		}

		$target_environment_id = ! empty( $environment_id ) ? $environment_id : ( $signal->environment_id ?? 0 );
		$admin                 = $signal->administrator ?? (object) [];
		$admin_capable         = $signal->admin_capable ?? (object) [];

		$collected_at = ! empty( $signal->collected_at ) ? gmdate( 'Y-m-d H:i:s', strtotime( $signal->collected_at ) ) : null;

		// Detect changes vs the most recent prior snapshot for this environment (baseline).
		$prior          = CaptainCore\SessionSnapshots::latest_for( $site_id, $target_environment_id );
		$prev_payload   = ! empty( $prior->payload ) ? json_decode( $prior->payload ) : null;
		$detection      = CaptainCore\SessionAnomalyDetector::detect( $signal, $prev_payload );

		CaptainCore\SessionSnapshots::insert( [
			"site_id"             => (int) $site_id,
			"environment_id"      => (int) $target_environment_id,
			"collected_at"        => $collected_at,
			"total_users"         => (int) ( $signal->total_users ?? 0 ),
			"session_token_rows"  => (int) ( $signal->session_token_rows ?? 0 ),
			"admin_users"         => (int) ( $admin->users ?? 0 ),
			"admin_sessions"      => (int) ( $admin->active_sessions ?? 0 ),
			"admin_unique_ips"    => (int) ( $admin->unique_ips ?? 0 ),
			"admin_capable_users" => (int) ( $admin_capable->users ?? ( $admin->users ?? 0 ) ),
			"injected_caps_count" => isset( $signal->injected_users ) ? count( (array) $signal->injected_users ) : 0,
			"super_admin_count"   => isset( $signal->super_admins ) ? count( (array) $signal->super_admins ) : 0,
			"anomaly_count"       => $detection['count'],
			"max_severity"        => $detection['max_severity'],
			"anomalies"           => wp_json_encode( $detection['anomalies'] ),
			"payload"             => wp_json_encode( $signal ),
			"created_at"          => current_time( 'mysql' ),
		] );

		// Surface fired anomalies on the activity timeline (one entry per snapshot that fired)
		// and record each one as a security signal (source "session") for review. Email is
		// not sent here; `wp captaincore session-alerts` sends a digest only when security
		// alert emails are turned on.
		if ( $detection['count'] > 0 ) {
			$session_env = ( new CaptainCore\Environments )->get( $target_environment_id );
			CaptainCore\MalwareFindings::record(
				(int) $site_id,
				(int) $target_environment_id,
				$session_env->environment ?? 'Production',
				'session',
				CaptainCore\SessionAnomalyDetector::to_findings( $detection['anomalies'] )
			);
			// New admins, super admins and injected caps go on a seven day watch (app/AdminWatches.php).
			CaptainCore\AdminWatches::open_from_anomalies( (int) $site_id, (int) $target_environment_id, $session_env->environment ?? 'Production', $detection['anomalies'], $signal );
			$lines = array_map( function ( $x ) { return "[{$x['severity']}] {$x['detail']}"; }, $detection['anomalies'] );
			CaptainCore\ActivityLog::log(
				'session_anomaly',
				'environment',
				(int) $target_environment_id,
				$domain_name ?: $site_name,
				"Session anomaly detected ({$detection['max_severity']}): " . implode( ' | ', $lines ),
				[ 'site_id' => (int) $site_id, 'environment_id' => (int) $target_environment_id, 'anomalies' => $detection['anomalies'] ]
			);
		}

		$response = [
			"response"      => "Stored session snapshot for site $site_id environment $target_environment_id",
			"anomalies"     => $detection['count'],
			"max_severity"  => $detection['max_severity'],
		];
	}

	// Store a spam signal: hashed IPs and emails of spam senders, and message fingerprints with
	// each verdict, reported by the CLI's fetch-site-data collector for Anchor Hosting Protect's
	// fleet reputation. Only hashes arrive; see CaptainCore\SpamSignals.
	if ( $command === 'spam-signal' and ! empty( $post->data ) ) {

		$signal = is_string( $post->data ) ? json_decode( $post->data ) : $post->data;
		if ( empty( $signal ) || ! is_object( $signal ) || ! isset( $signal->items ) || ! is_array( $signal->items ) ) {
			return new WP_Error( 'spam_signal_invalid', 'Invalid spam-signal payload', [ 'status' => 400 ] );
		}
		if ( empty( $environment_id ) ) {
			return new WP_Error( 'spam_signal_environment', 'Unknown environment', [ 'status' => 400 ] );
		}

		$stored   = CaptainCore\SpamSignals::record( (int) $site_id, (int) $environment_id, $signal->items );
		$response = [ "response" => "Stored $stored spam signals for site $site_id environment $environment_id" ];
	}

	// The fleet spam list for Breakwater. The CLI fetches it once per sweep and pushes it to every
	// site running Breakwater whose copy is older. Hashes only; see CaptainCore\SpamSignals::export().
	if ( $command === 'spam-reputation' ) {
		$response = CaptainCore\SpamSignals::export();
	}

	// Add capture
	if ( $command === 'new-capture' ) {

		$environment_id = ( new CaptainCore\Site( $site_id ) )->fetch_environment_id( $environment );
		$captures       = new CaptainCore\Captures();
		$capture_lookup = $captures->where( [ "site_id" => $site_id, "environment_id" => $environment_id ] );
		if ( count( $capture_lookup ) > 0 ) {
			$current_capture_pages = json_decode( $capture_lookup[0]->pages );
		}

		$git_commit_short = substr( $data->git_commit, 0, 7 );
		$image_ending     = "_{$data->created_at}_{$git_commit_short}.jpg";
		$capture_pages    = explode( ",", $data->capture_pages );
		$captured_pages   = explode( ",", $data->captured_pages );
		$no_screenshot    = CaptainCore\Site::capture_pages_without_screenshots( $environment_id );
		$pages = [];
		foreach( $capture_pages as $page ) {
			$page_name = str_replace( "/", "#", $page );

			// Tracked for HTML drift only; the CLI never screenshots these.
			if ( in_array( $page, $no_screenshot, true ) ) {
				continue;
			}

			// Add page with new screenshot
			if ( in_array( $page, $captured_pages ) ) {
				$pages[] = [
					"name"  => $page,
					"image" => "{$page_name}{$image_ending}",
				];
				continue;
			}

			// Lookup current image from DB
			$current_image = "";
			foreach($current_capture_pages as $current_capture_page) {
				if ($page == $current_capture_page->name) {
					$current_image = $current_capture_page->image;
					break;
				}
			}

			// Otherwise add image to current screenshot
			$pages[] = [
				"name"  => $page,
				"image" => $current_image,
			];
		}

		// Format for mysql timestamp format. Changes "1530817828" to "2018-06-20 09:15:20"
		$epoch      = $data->created_at;
		$created_at = new DateTime("@$epoch");  // convert UNIX timestamp to PHP DateTime
		$created_at = $created_at->format('Y-m-d H:i:s'); // output = 2017-01-01 00:00:00

		$new_capture = [
			'site_id'        => $site_id,
			'environment_id' => $environment_id,
			'created_at'     => $created_at,
			'git_commit'     => $data->git_commit,
			'pages'          => json_encode( $pages ),
		];

		( new CaptainCore\Captures )->insert( $new_capture );

		// Update pointer to new thumbnails for environment
		$environment              = ( new CaptainCore\Environments )->get( $environment_id );
		$details                  = ( isset( $environment->details ) ? json_decode( $environment->details ) : (object) [] );
		$details->screenshot_base = "{$data->created_at}_{$git_commit_short}";
		( new CaptainCore\Environments )->update( [ "screenshot" => true, "details" => json_encode( $details ) ], [ "environment_id" => $environment_id ] );

		// Sync cache to ensure Listings page sees the new capture immediately
		CaptainCore\Sites::update_environments_cache( $site_id );

	}

	if ( $command === 'site-get-raw' ) {
		$site = new CaptainCore\Site( $post->site_id );
		$response = [
			"response" => "Fetching site {$post->site_id}",
			"site"     => $site->get_raw(),
		];
	}

	if ( $command === 'site-delete' ) {
		$removed  = ( new CaptainCore\Site( intval( $post->site_id ) ) )->delete();
		$response = [
			"response" => "Delete site {$post->site_id}",
			"removed"  => $removed,
		];
	}

	if ( $command === 'account-get-raw' ) {
		$account = new CaptainCore\Account( $post->account_id, true );
		$response = [
			"response" => "Fetching account {$post->account_id}",
			"account"  => $account->get_raw(),
		];
	}

	if ( $command === 'configuration-get' ) {
		$configurations = ( new CaptainCore\Configurations )->get();
		$response       = [
			"response"       => "Fetching configurations",
			"configurations" => $configurations,
		];
	}

	if ( $command === 'default-get' ) {
		$defaults = ( new CaptainCore\Defaults )->get();
		$response = [
			"response" => "Fetching global defaults",
			"defaults" => $defaults,
		];
	}

	if ( $command === 'providers-list-raw' ) {
		$providers = ( new CaptainCore\Providers )->all();
		$response  = [
			"response"  => "Fetching providers",
			"providers" => $providers,
		];
	}

	// Updates visits and storage usage
	if ( $command === 'usage-update' ) {

		$current_environment = ( new CaptainCore\Environments )->get( $post->data->environment_id );

		// If visits is 0, keep the current value to avoid overwriting with failed API data
		$update_data = (array) $post->data;
		if ( empty( $update_data['visits'] ) || $update_data['visits'] === '0' ) {
			$update_data['visits'] = $current_environment->visits;
		}

		// The months the visit total was summed from (the same Fathom
		// request), for the Overview card's bars. Kept in details with one
		// JSON_SET so nothing else stored there is rewritten (JSON_EXTRACT,
		// not CAST AS JSON, which MariaDB lacks).
		$monthly = $update_data['visits_monthly'] ?? null;
		unset( $update_data['visits_monthly'] );
		if ( is_array( $monthly ) && $current_environment ) {
			$months = [];
			foreach ( $monthly as $row ) {
				$row = (array) $row;
				$m   = (string) ( $row['m'] ?? '' );
				if ( preg_match( '/^\d{4}-\d{2}$/', $m ) ) {
					$months[ $m ] = max( 0, (int) ( $row['v'] ?? 0 ) );
				}
			}
			ksort( $months );
			$months = array_slice( $months, -13, null, true );
			if ( $months && array_sum( $months ) > 0 ) {
				$list = [];
				foreach ( $months as $m => $v ) {
					$list[] = [ 'm' => $m, 'v' => $v ];
				}
				global $wpdb;
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$wpdb->base_prefix}captaincore_environments SET details = JSON_SET(IF(JSON_VALID(details), details, '{}'), '$.visits_monthly', JSON_EXTRACT(%s, '$')) WHERE environment_id = %d",
					wp_json_encode( $list ), (int) $current_environment->environment_id ) );
			}
		}

		( new CaptainCore\Environments )->update( $update_data, [ "environment_id" => $post->data->environment_id ] );

		$response = [
			"response"    => "Completed usage-update for $site_id",
			"environment" => (object) $update_data,
		];

		( new CaptainCore\Site( $current_environment->site_id ) )->update_details();

	}

	return $response;

}

/**
 * REST API callback to update a process log entry.
 *
 * @param WP_REST_Request $request The request object.
 * @return WP_REST_Response|WP_Error The response object.
 */
function captaincore_update_log_entry_func( WP_REST_Request $request ) {
	$process_log        = (object) $request->get_json_params();
	$site_ids           = array_column( $process_log->websites, 'site_id' );

	// The permission callback authorizes the id in the route. Writing the one
	// from the body instead meant a caller could authorize against a log they
	// own and edit a different one.
	$process_log_id = intval( $request['id'] );
	if ( ! empty( $process_log->process_log_id ) && (int) $process_log->process_log_id !== $process_log_id ) {
		return new WP_Error( 'id_mismatch', 'Log id does not match the route.', [ 'status' => 400 ] );
	}
	$process_log_update = [
		'process_id'   => $process_log->process_id,
		'user_id'      => get_current_user_id(),
		'description'  => str_replace( "\'", "'", $process_log->description_raw ),
		'public'       => $process_log->public,
		'status'       => $process_log->status,
		'updated_at'   => date( 'Y-m-d H:i:s' ),
	];
	if ( ! empty( $process_log->created_at_raw ) ) {
		$process_log_update['created_at']   = $process_log->created_at_raw;
		$process_log_update['completed_at'] = $process_log->created_at_raw;
	}
	( new CaptainCore\ProcessLogs )->update( (array) $process_log_update, [ "process_log_id" => $process_log_id ] );
	( new CaptainCore\ProcessLog( $process_log_id ) )->assign_sites( $site_ids );
	if ( isset( $process_log->files ) && is_array( $process_log->files ) ) {
		$default_site_id = ! empty( $site_ids ) ? (int) $site_ids[0] : null;
		( new CaptainCore\ProcessLog( $process_log_id ) )->assign_files( $process_log->files, $default_site_id, $site_ids );
	}
	$timelines = [];
	foreach ( $site_ids as $site_id ) {
		$timelines[ $site_id ] = ( new CaptainCore\Site( $site_id ) )->process_logs();
	}
	return new WP_REST_Response( $timelines, 200 );
}

function captaincore_process_logs_list_func( WP_REST_Request $request ) {
	$process_logs = ( new CaptainCore\ProcessLogs )->list();
	return $process_logs;
}

function captaincore_process_logs_create_func( WP_REST_Request $request ) {
	$site_ids   = $request->get_param( 'site_ids' );
	$process_id = $request->get_param( 'process_id' );
	$description = $request->get_param( 'description' );
	$files      = $request->get_param( 'files' );

	if ( ! empty( $site_ids ) && ! captaincore_verify_permissions( $site_ids ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	if ( empty( $site_ids ) && ! ( new CaptainCore\User )->is_admin() ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$time_now        = date( 'Y-m-d H:i:s' );
	$process_log_new = [
		'process_id'   => $process_id,
		'user_id'      => get_current_user_id(),
		'public'       => 1,
		'description'  => $description,
		'status'       => 'completed',
		'created_at'   => $time_now,
		'updated_at'   => $time_now,
		'completed_at' => $time_now,
	];
	$process_log     = new CaptainCore\ProcessLogs();
	$process_log_id  = $process_log->insert( $process_log_new );
	if ( ! empty( $site_ids ) ) {
		( new CaptainCore\ProcessLog( $process_log_id ) )->assign_sites( $site_ids );
	}
	if ( ! empty( $files ) && is_array( $files ) ) {
		$default_site_id = ! empty( $site_ids ) ? (int) $site_ids[0] : null;
		( new CaptainCore\ProcessLog( $process_log_id ) )->assign_files( $files, $default_site_id, $site_ids );
	}
	$timelines = [];
	foreach ( (array) $site_ids as $site_id ) {
		$timelines[ $site_id ] = ( new CaptainCore\Site( $site_id ) )->process_logs();
	}
	return $timelines;
}

function captaincore_site_lookup_func( WP_REST_Request $request ) {
	$domain = $request->get_param( 'domain' );
	if ( empty( $domain ) ) {
		return new WP_Error( 'missing_domain', 'A domain parameter is required.', [ 'status' => 400 ] );
	}

	// Strip protocol and trailing slash for flexible matching
	$domain = preg_replace( '#^https?://#', '', rtrim( $domain, '/' ) );

	// Search environments by home_url (try https, http, with/without www)
	$variants = [
		"https://{$domain}",
		"http://{$domain}",
		"https://www.{$domain}",
		"http://www.{$domain}",
	];

	// Also handle if domain already has www
	if ( str_starts_with( $domain, 'www.' ) ) {
		$bare = substr( $domain, 4 );
		$variants = array_merge( $variants, [
			"https://{$bare}",
			"http://{$bare}",
		]);
	}

	foreach ( $variants as $url ) {
		$results = ( new CaptainCore\Environments )->where( [ "home_url" => $url ] );
		if ( ! empty( $results ) ) {
			$env  = $results[0];
			$site = CaptainCore\Sites::get( $env->site_id );
			$details        = json_decode( $env->details );
			$site_details   = ! empty( $site->details ) ? json_decode( $site->details ) : null;
			$home_directory = $env->home_directory;
			if ( empty( $home_directory ) && ! empty( $details->home_directory ) ) {
				$home_directory = $details->home_directory;
			}

			$environment_vars = [];
			if ( ! empty( $site_details->environment_vars ) && is_array( $site_details->environment_vars ) ) {
				foreach ( $site_details->environment_vars as $var ) {
					if ( ! empty( $var->key ) ) {
						$environment_vars[] = [
							'key'   => $var->key,
							'value' => $var->value ?? '',
						];
					}
				}
			}

			return [
				'site_id'          => (int) $env->site_id,
				'environment_id'   => (int) $env->environment_id,
				'environment'      => $env->environment,
				'name'             => $site->name ?? $domain,
				'home_url'         => $env->home_url,
				'ssh_connection'   => "ssh {$env->username}@{$env->address} -p {$env->port}",
				'home_directory'   => $home_directory ?: '',
				'environment_vars' => $environment_vars,
			];
		}
	}

	return new WP_Error( 'not_found', "No site found for domain: {$domain}", [ 'status' => 404 ] );
}

function captaincore_process_logs_get_func( WP_REST_Request $request ) {
	$process_log_id = intval( $request['id'] );
	$process_log    = ( new CaptainCore\ProcessLog( $process_log_id ) )->get();
	if ( ! $process_log ) {
		return new WP_Error( 'not_found', 'Log entry not found.', [ 'status' => 404 ] );
	}
	$user = new CaptainCore\User();
	if ( ! $user->is_admin() ) {
		$existing_log = ( new CaptainCore\ProcessLogs )->get( $process_log_id );
		if ( $existing_log && $existing_log->user_id != get_current_user_id() ) {
			$site_ids = array_column( ( new CaptainCore\ProcessLogSite )->where( [ "process_log_id" => $process_log_id ] ), 'site_id' );
			if ( empty( $site_ids ) || ! captaincore_verify_permissions( $site_ids ) ) {
				return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
			}
		}
	}
	return $process_log;
}

function captaincore_process_logs_delete_func( WP_REST_Request $request ) {
	$process_log_id = intval( $request['id'] );

	// Get associated site IDs before deleting
	$site_ids = array_column( ( new CaptainCore\ProcessLogSite )->where( [ "process_log_id" => $process_log_id ] ), 'site_id' );

	// Delete associated site relationships
	$process_log_sites = ( new CaptainCore\ProcessLogSite )->where( [ "process_log_id" => $process_log_id ] );
	foreach ( $process_log_sites as $record ) {
		( new CaptainCore\ProcessLogSite )->delete( $record->process_log_site_id );
	}

	// Delete the log entry
	( new CaptainCore\ProcessLogs )->delete( $process_log_id );

	// Return updated timelines for all affected sites
	$timelines = [];
	foreach ( $site_ids as $site_id ) {
		$timelines[ $site_id ] = ( new CaptainCore\Site( $site_id ) )->process_logs();
	}
	return $timelines;
}

function captaincore_accounts_func( $request ) {
	return ( new CaptainCore\Accounts )->list();
}

function captaincore_accounts_create_func( $request ) {
	$name        = $request->get_param( "name" );
	$time_now    = date("Y-m-d H:i:s");
	$new_account = [ 
		"name"       => trim( $name ),
		"status"     => "active",
		"created_at" => $time_now,
		"updated_at" => $time_now,
		"defaults"   => json_encode( [ 
			"email"    => "",
			"timezone" => "",
			"recipes"  => [],
			"users"    => [],
		] )
	];
	if ( defined( 'CAPTAINCORE_CUSTOM_DOMAIN' ) ) {
		$account_portal = CaptainCore\AccountPortals::current();
		$new_account["account_portal_id"] = $account_portal->account_portal_id;
	}
	$account_id = ( new CaptainCore\Accounts )->insert( $new_account );
	// Attach the creator to the account so a non-admin can't create an account
	// they have no access to (admins manage every account, so skip them).
	$user = new CaptainCore\User;
	if ( ! $user->is_admin() ) {
		$user->insert_accounts( [ $account_id ] );
	}
	( new CaptainCore\Account( $account_id, true ) )->calculate_totals();
	( new CaptainCore\Account( $account_id, true ) )->sync();
	return $account_id;
}


/**
 * The configuration object as the current viewer is allowed to see it.
 *
 * Configurations::get() returns the whole captaincore_configurations option and
 * the admin writer stores arbitrary keys in it, so a denylist of one key only
 * held until the next server-side secret was added. Non-admins - including
 * logged-out visitors, since the legacy template renders for the invite and
 * connect flows - get an explicit allow-list of the keys the interface reads,
 * so anything new is private by default rather than public by default.
 *
 * intercom_secret_key is the HMAC key for Intercom identity verification (used
 * server-side in User->intercom_hash); leaking it lets anyone forge a
 * verification hash for any email. The frontend only needs intercom_embed_id.
 *
 * @return object
 */
function captaincore_configurations_for_current_user() {
	$configurations = ( new CaptainCore\Configurations )->get();

	if ( is_user_logged_in() && ( new CaptainCore\User )->is_admin() ) {
		return $configurations;
	}

	$public = [
		'name', 'path', 'url', 'mode', 'colors',
		'logo', 'logo_only', 'logo_width',
		'dns_introduction', 'dns_introduction_html', 'dns_nameservers',
		'hosting_plans', 'usage_pricing', 'maintenance_pricing',
		'woocommerce', 'scheduled_tasks', 'remote_upload_uri',
		'intercom_embed_id',
	];

	return (object) array_intersect_key( (array) $configurations, array_flip( $public ) );
}

function captaincore_configurations_func( $request ) {
	return captaincore_configurations_for_current_user();
}

function captaincore_configurations_update_func( $request ) {
	$configurations = $request->get_param( "configurations" );
	return ( new CaptainCore\Configurations )->update( $configurations );
}

function captaincore_subscriptions_func( $request ) {
	return ( new CaptainCore\User )->subscriptions();
}

function captaincore_subscription_details_func( $request ) {
    $account_id = $request->get_param( "id" );
    return ( new CaptainCore\User )->get_subscription_details( $account_id );
}

function captaincore_upcoming_subscriptions_func( $request ) {
	return ( new CaptainCore\User )->upcoming_subscriptions();
}

function captaincore_billing_func( $request ) {
	$billing = ( new CaptainCore\User )->billing();
	// Country/state lists for the billing-details form on the payment screen.
	// They ride this response rather than the page boot: ~50KB that only the
	// billing screen and a payable invoice ever need.
	$billing->countries = [];
	$billing->states    = (object) [];
	if ( function_exists( 'WC' ) && class_exists( 'WC_Countries' ) ) {
		foreach ( ( new WC_Countries )->get_allowed_countries() as $code => $label ) {
			$billing->countries[] = [ 'value' => $code, 'title' => html_entity_decode( $label ) ];
		}
		$billing->states = array_filter( WC()->countries->get_allowed_country_states() );
	}
	return $billing;
}

function captaincore_accounts_get_func( WP_REST_Request $request ) {
	$account_id = intval( $request['id'] );
	$user = new CaptainCore\User;
	if ( ! $user->is_admin() && ! $user->verify_accounts( [ $account_id ] ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	// A deleted account can still be linked from a site's billing account or
	// an old URL, and every step below assumes the row exists.
	if ( empty( CaptainCore\Accounts::get( $account_id ) ) ) {
		return new WP_Error( 'not_found', 'Account not found.', [ 'status' => 404 ] );
	}
	$account = new CaptainCore\Account( $account_id );
	$account->calculate_usage();
	$account->calculate_totals();
	return $account->fetch();
}

/**
 * Whether the current user may run each of the given recipes by id.
 *
 * A recipe body is operator-authored script that gets piped into a shell on a
 * managed site, and Recipes::list() deliberately withholds other users' private
 * recipes and blanks the content of public ones - so running one BY ID has to
 * be gated the same way. Public, own, or admin.
 *
 * Kept as one helper because there are three doors into this capability
 * (/run/code, the sites/cli recipe branch, and account site defaults) and the
 * third one shipped without the check.
 *
 * @param array $recipe_ids Recipe ids to test.
 * @return bool True when every id is available to the caller.
 */
function captaincore_verify_recipe_permissions( $recipe_ids = [] ) {
	$recipe_ids = array_filter( array_map( 'intval', (array) $recipe_ids ) );
	if ( empty( $recipe_ids ) ) {
		return true;
	}
	if ( ( new CaptainCore\User )->is_admin() ) {
		return true;
	}
	$user_id = get_current_user_id();
	foreach ( array_unique( $recipe_ids ) as $recipe_id ) {
		$recipe = CaptainCore\Recipes::get( $recipe_id );
		if ( ! $recipe ) {
			return false;
		}
		if ( empty( $recipe->public ) && $recipe->user_id != $user_id ) {
			return false;
		}
	}
	return true;
}

function captaincore_accounts_defaults_func( WP_REST_Request $request ) {
	$user       = new CaptainCore\User;
	$account_id = intval( $request['id'] );
	$record     = (object) $request->get_json_params();

	// Site defaults seed admin users onto new sites — full-access members and
	// admins only; sites-only/domains-only tiers cannot write them.
	if ( ! $user->is_admin() ) {
		if ( ! $user->verify_accounts( [ $account_id ] ) ) {
			return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
		}
		$level = $user->account_level( $account_id );
		if ( ! in_array( $level, [ 'full-billing', 'full' ], true ) ) {
			return new WP_Error( 'permission_denied', 'Your access level does not allow editing site defaults.', [ 'status' => 403 ] );
		}
	}

	if ( ! isset( $record->defaults['users'] ) ) {
		$record->defaults['users'] = [];
	}
	if ( ! isset( $record->defaults['recipes'] ) ) {
		$record->defaults['recipes'] = [];
	}

	// Site defaults are the third way to run a recipe by id: `site
	// deploy-defaults` reads this list and pipes each recipe body into a shell
	// on the account's sites. /run/code and the sites/cli recipe branch both
	// test access before resolving stored content, so this has to as well -
	// otherwise another user's private recipe runs on a host the caller picks.
	$recipe_ids = array_map( 'intval', (array) $record->defaults['recipes'] );
	if ( ! captaincore_verify_recipe_permissions( $recipe_ids ) ) {
		return new WP_Error( 'permission_denied', 'One or more of the selected recipes is not available to you.', [ 'status' => 403 ] );
	}
	$record->defaults['recipes'] = $recipe_ids;

	( new CaptainCore\Accounts )->update( [ "defaults" => json_encode( $record->defaults ) ], [ "account_id" => $account_id ] );
	( new CaptainCore\Account( $account_id, true ) )->sync();
	return "Record updated.";
}

function captaincore_accounts_invite_func( WP_REST_Request $request ) {
	$account_id = intval( $request['id'] );
	$user = new CaptainCore\User;
	if ( ! $user->is_admin() && ! $user->verify_accounts( [ $account_id ] ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	if ( ! $user->is_admin() ) {
		$level = $user->account_level( $account_id );
		if ( ! in_array( $level, [ 'full-billing', 'full' ] ) ) {
			return new WP_Error( 'permission_denied', 'Your access level does not allow sending invites.', [ 'status' => 403 ] );
		}
	}
	$invite_level = $request->get_param( 'level' );
	$valid_levels = [ 'full', 'sites-only', 'domains-only' ];
	if ( empty( $invite_level ) || ! in_array( $invite_level, $valid_levels ) ) {
		$invite_level = 'full';
	}
	$account  = new CaptainCore\Account( $account_id );
	// The invite is mailed from the platform's own sender, so the recipient has
	// to be an address and nothing else.
	$invite   = sanitize_email( (string) $request->get_param( 'invite' ) );
	if ( empty( $invite ) || ! is_email( $invite ) ) {
		return new WP_Error( 'invalid_email', 'Enter a valid email address to invite.', [ 'status' => 400 ] );
	}
	$response = $account->invite( $invite, $invite_level );
	return $response;
}

function captaincore_accounts_invite_delete_func( WP_REST_Request $request ) {
	$account_id = intval( $request['id'] );
	$invite_id  = intval( $request['invite_id'] );
	$user = new CaptainCore\User;
	if ( ! $user->is_admin() && ! $user->verify_accounts( [ $account_id ] ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	if ( ! $user->is_admin() && $user->account_level( $account_id ) !== 'full-billing' ) {
		return new WP_Error( 'permission_denied', 'Only billing owners can delete invites.', [ 'status' => 403 ] );
	}
	$account = new CaptainCore\Account( $account_id );
	$account->invite_delete( $invite_id );
	return "Invite deleted.";
}

function captaincore_domains_create_func( WP_REST_Request $request ) {
	$user   = new CaptainCore\User;
	$errors = [];
	$name   = trim( $request->get_param( 'name' ) ?? '' );
	$account_id     = intval( $request->get_param( 'account_id' ) );
	$create_dns_zone = $request->get_param( 'create_dns_zone' ) !== false;

	// The name is interpolated into registrar and Mailgun API paths - including
	// the transfer auth-code endpoint - and rendered in both dashboards, so it
	// has to look like a hostname rather than be whatever was typed.
	$name = strtolower( trim( $name ) );
	if ( ! empty( $name ) && ! preg_match( '/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $name ) ) {
		$errors[] = "Domain name is not valid.";
	}
	if ( empty( $name ) ) {
		$errors[] = "Domain can't be empty.";
	}

	if ( ! $user->is_admin() ) {
		$site_id = intval( $request->get_param( 'site_id' ) );
		if ( empty( $site_id ) ) {
			$errors[] = "Website must be selected.";
		} else {
			if ( ! captaincore_verify_permissions( $site_id ) ) {
				$errors[] = "Permission denied for selected site.";
			} else {
				$site = CaptainCore\Sites::get( $site_id );
				if ( $site && ! empty( $site->customer_id ) ) {
					$account_id = $site->customer_id;
				} else {
					$errors[] = "Selected site does not have a valid customer assigned.";
				}
			}
		}
	}

	$domain_exists = ( new CaptainCore\Domains )->where( [ "name" => $name ] );
	if ( count( $domain_exists ) > 0 ) {
		$errors[] = "Domain has already been added.";
	}

	if ( empty( $account_id ) ) {
		$errors[] = "Account can't be empty.";
	}

	if ( count( $errors ) > 0 ) {
		return [ "errors" => $errors ];
	}

	$time_now  = date( 'Y-m-d H:i:s' );
	$domain_id = ( new CaptainCore\Domains )->insert( [
		"name"       => $name,
		'updated_at' => $time_now,
		'created_at' => $time_now,
	] );

	( new CaptainCore\Domain( $domain_id ) )->insert_accounts( [ $account_id ] );

	$remote_id = null;
	if ( $create_dns_zone ) {
		$link_existing = $user->is_admin();
		$response = ( new CaptainCore\Domain( $domain_id ) )->fetch_remote_id( $link_existing );
		if ( is_array( $response ) && isset( $response['errors'] ) ) {
			return [ "errors" => $response['errors'] ];
		}
		$remote_id = $response;
	}

	return [ "name" => $name, "domain_id" => $domain_id, "remote_id" => $remote_id ];
}

function captaincore_domains_delete_func( WP_REST_Request $request ) {
	$response = ( new CaptainCore\Domains )->delete_domain( $request['id'] );
	if ( ! empty( $response['errors'] ) ) {
		$status = $response['errors'] === 'Domain not found.' ? 404 : 403;
		return new WP_Error( 'domain_delete_failed', $response['errors'], [ 'status' => $status ] );
	}
	return $response;
}

/**
 * Required billing fields, labelled. A card cannot be attached without them:
 * Stripe wants the owner address for AVS and WooCommerce has nothing to bill
 * to without a name and country. State counts only where the country has one.
 *
 * @return array Labels of the fields the current customer is still missing.
 */
function captaincore_billing_address_missing( $user_id ) {
	if ( ! class_exists( 'WC_Customer' ) ) {
		return [];
	}
	$customer = new WC_Customer( $user_id );
	$required = [
		'first_name' => 'First name',
		'last_name'  => 'Last name',
		'address_1'  => 'Street address',
		'city'       => 'City',
		'postcode'   => 'ZIP / Postal code',
		'country'    => 'Country',
		'email'      => 'Email',
	];
	$address = $customer->get_billing();
	$missing = [];
	foreach ( $required as $key => $label ) {
		if ( empty( $address[ $key ] ) || trim( (string) $address[ $key ] ) === '' ) {
			$missing[] = $label;
		}
	}
	if ( ! empty( $address['country'] ) && function_exists( 'WC' ) ) {
		$states = WC()->countries->get_states( $address['country'] );
		if ( ! empty( $states ) && empty( $address['state'] ) ) {
			$missing[] = 'State';
		}
	}
	return $missing;
}

function captaincore_billing_pay_invoice_func( WP_REST_Request $request ) {
	$user      = new CaptainCore\User;
	$source_id = $request->get_param( 'source_id' );
	$value     = $request->get_param( 'value' );
	$payment_id = $request->get_param( 'payment_id' );

	// Verify the caller owns the invoice (WooCommerce order) before paying or
	// mutating it — mirrors captaincore_invoices_get_func. Without this any
	// logged-in user can target another account's order by id.
	$order = wc_get_order( $value );
	if ( ! $order ) {
		return new WP_Error( 'not_found', 'Invoice not found.', [ 'status' => 404 ] );
	}
	if ( ! $user->is_admin() ) {
		$account_id = $order->get_meta( 'captaincore_account_id' );
		if ( ! $account_id || ! $user->verify_accounts( [ $account_id ] ) ) {
			return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
		}
	}

	if ( $source_id ) {
		$missing = captaincore_billing_address_missing( $user->user_id() );
		if ( $missing ) {
			return (object) [ 'error' => 'Billing details are required before a card can be added: ' . implode( ', ', $missing ) . '.' ];
		}
		$response = $user->add_payment_method( $source_id );
		if ( isset( $response->error ) ) {
			return $response;
		}
		$payment_tokens = WC_Payment_Tokens::get_customer_tokens( $user->user_id() );
		foreach ( $payment_tokens as $payment_token ) {
			if ( $payment_token->get_token() == $source_id ) {
				$result = $user->pay_invoice( $value, $payment_token->get_id() );
				$user->set_as_primary( $payment_token->get_id() );
				return $result;
			}
		}
		return new WP_Error( 'payment_failed', 'Payment method not found.', [ 'status' => 400 ] );
	}

	$result = $user->pay_invoice( $value, $payment_id );
	$user->set_as_primary( $payment_id );
	return $result;
}

function captaincore_billing_set_primary_func( WP_REST_Request $request ) {
	$user = new CaptainCore\User;
	$user->set_as_primary( $request['id'] );
	return [ 'success' => true ];
}

function captaincore_billing_add_payment_func( WP_REST_Request $request ) {
	$user      = new CaptainCore\User;
	$source_id = $request->get_param( 'source_id' );
	$missing   = captaincore_billing_address_missing( $user->user_id() );
	if ( $missing ) {
		return (object) [ 'error' => 'Billing details are required before a card can be added: ' . implode( ', ', $missing ) . '.' ];
	}
	$response = $user->add_payment_method( $source_id );
	return $response;
}

function captaincore_billing_delete_payment_func( WP_REST_Request $request ) {
	$user = new CaptainCore\User;
	$user->delete_payment_method( $request['id'] );
	return [ 'success' => true ];
}

function captaincore_billing_cancel_plan_func( WP_REST_Request $request ) {
	$user                 = new CaptainCore\User;
	$current_subscription = (object) $request->get_param( 'subscription' );
	$current_user         = $user->fetch();
	$billing              = $user->billing();
	if ( empty( $current_subscription->account_id ) || empty( $current_subscription->name ) ) {
		return new WP_Error( 'missing_data', 'Missing required data.', [ 'status' => 400 ] );
	}
	foreach ( $billing->subscriptions as $subscription ) {
		if ( $subscription->account_id == $current_subscription->account_id && $subscription->name == $current_subscription->name ) {
			CaptainCore\Mailer::send_cancel_plan_request( $current_subscription, $current_user );
		}
	}
	return [ 'success' => true ];
}

function captaincore_billing_request_plan_changes_func( WP_REST_Request $request ) {
	$user         = new CaptainCore\User;
	$current_user = $user->fetch();
	$subscription = (object) $request->get_param( 'subscription' );
	if ( empty( $subscription->account_id ) || empty( $subscription->name ) ) {
		return new WP_Error( 'missing_data', 'Missing required data.', [ 'status' => 400 ] );
	}
	// The request is mailed to staff as a plan change on a named account, so the
	// caller has to actually hold that subscription. Without this, any signed-in
	// customer could raise a change request against someone else's account. The
	// cancel-plan peer below has always checked this; this one was missed.
	$billing = $user->billing();
	foreach ( $billing->subscriptions as $owned ) {
		if ( $owned->account_id == $subscription->account_id && $owned->name == $subscription->name ) {
			CaptainCore\Mailer::send_plan_change_request( $subscription, $current_user );
			return [ 'success' => true ];
		}
	}
	return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
}

function captaincore_billing_update_func( WP_REST_Request $request ) {
	$user     = new CaptainCore\User;
	// A partial payload is legitimate (the address dialog saves what is typed),
	// so read every field defensively rather than off an assumed shape.
	$billing  = (array) $request->get_param( 'address' );
	$field    = function ( $key ) use ( $billing ) {
		return isset( $billing[ $key ] ) ? sanitize_text_field( (string) $billing[ $key ] ) : '';
	};
	$customer = new WC_Customer( $user->user_id() );
	$customer->set_billing_address_1( $field( 'address_1' ) );
	$customer->set_billing_address_2( $field( 'address_2' ) );
	$customer->set_billing_city( $field( 'city' ) );
	$customer->set_billing_company( $field( 'company' ) );
	$customer->set_billing_country( $field( 'country' ) );
	$customer->set_billing_email( sanitize_email( isset( $billing['email'] ) ? (string) $billing['email'] : '' ) );
	$customer->set_billing_first_name( $field( 'first_name' ) );
	$customer->set_billing_last_name( $field( 'last_name' ) );
	$customer->set_billing_phone( $field( 'phone' ) );
	$customer->set_billing_postcode( $field( 'postcode' ) );
	$customer->set_billing_state( $field( 'state' ) );
	$customer->save();
	return [ 'success' => true ];
}

function captaincore_site_requests_list_func( WP_REST_Request $request ) {
	return ( new CaptainCore\User )->fetch_requested_sites();
}

function captaincore_site_requests_create_func( WP_REST_Request $request ) {
	$user  = new CaptainCore\User;
	$value = $request->get_param( 'request' );
	$user->request_site( $value );
	return $user->fetch_requested_sites();
}

// ── CaptainCore Chat callbacks (rules in app/Chat.php) ──

// Every stored change goes to the live relay (no-op until it is configured).
add_action( 'captaincore_chat_event', [ 'CaptainCore\ChatRelay', 'publish' ], 10, 3 );

// Unread chat replies go out by email (CaptainCore\ChatNotify). WP-Cron
// checks every minute; chat requests nudge it too, so a quiet cron only
// delays an email until the next chat request.
add_filter( 'cron_schedules', function ( $schedules ) {
	$schedules['captaincore_minute']       = [ 'interval' => 60, 'display' => 'Every minute (CaptainCore)' ];
	$schedules['captaincore_five_minutes'] = [ 'interval' => 300, 'display' => 'Every five minutes (CaptainCore)' ];
	return $schedules;
} );

// The Route 53 DNS replica: a Constellix write queues its zone, and every
// five minutes the queue syncs and flattened ANAMEs re-resolve (DnsReplica::tick).
add_action( 'captaincore_constellix_zone_changed', [ 'CaptainCore\DnsReplica', 'constellix_changed' ], 10, 3 );
add_action( 'captaincore_dns_tick', [ 'CaptainCore\DnsReplica', 'tick' ] );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'captaincore_dns_tick' ) ) {
		wp_schedule_event( time() + 300, 'captaincore_five_minutes', 'captaincore_dns_tick' );
	}
} );
function captaincore_schedule_chat_notify() {
	if ( ! wp_next_scheduled( 'captaincore_chat_notify' ) ) {
		wp_schedule_event( time() + 60, 'captaincore_minute', 'captaincore_chat_notify' );
	}
}
add_action( 'init', 'captaincore_schedule_chat_notify' );
add_action( 'captaincore_chat_notify', [ 'CaptainCore\ChatNotify', 'run_due' ] );

function captaincore_chat_token_func( WP_REST_Request $request ) {
	CaptainCore\ChatNotify::run_due( 5 );
	return CaptainCore\ChatRelay::token( get_current_user_id() );
}

function captaincore_chat_conversations_func( WP_REST_Request $request ) {
	CaptainCore\Chat::wake_snoozed();
	CaptainCore\ChatNotify::run_due( 5 );
	$user_id = get_current_user_id();
	$out     = [ 'conversations' => CaptainCore\Chat::conversations( $user_id, [
		'status'   => (string) $request->get_param( 'status' ),
		'q'        => (string) $request->get_param( 'q' ),
		'customer' => (int) $request->get_param( 'customer' ),
		'site'     => (int) $request->get_param( 'site' ),
		'before'   => (int) $request->get_param( 'before' ),
		'limit'    => (int) $request->get_param( 'limit' ),
		'drafts'   => (bool) $request->get_param( 'drafts' ),
		'kind'     => (string) $request->get_param( 'kind' ),
	] ) ];
	if ( CaptainCore\Chat::is_operator( $user_id ) ) {
		$out['counts'] = CaptainCore\Chat::counts();
	}
	// AI Relay's queue counts ride along on every list, for its nav badge.
	$out['relay_counts'] = CaptainCore\Chat::relay_counts( $user_id );
	return $out;
}

function captaincore_chat_create_func( WP_REST_Request $request ) {
	// JSON, or multipart when files ride along (the composer's attachments).
	$result = CaptainCore\Chat::create( get_current_user_id(), (array) ( $request->get_json_params() ?: $request->get_body_params() ), $request->get_file_params()['files'] ?? [] );
	return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 201 );
}

function captaincore_chat_conversation_func( WP_REST_Request $request ) {
	return CaptainCore\Chat::conversation( get_current_user_id(), (int) $request['id'], [
		'before' => (int) $request->get_param( 'before' ),
		'limit'  => (int) $request->get_param( 'limit' ),
	] );
}

function captaincore_chat_logs_func( WP_REST_Request $request ) {
	return CaptainCore\Chat::log_options( get_current_user_id(), (int) $request['id'], [
		'site' => (int) $request->get_param( 'site' ),
		'q'    => (string) $request->get_param( 'q' ),
	] );
}

function captaincore_chat_draft_func( WP_REST_Request $request ) {
	$user_id = get_current_user_id();
	if ( ! CaptainCore\Chat::is_operator( $user_id ) || ! CaptainCore\Chat::viewable( $user_id, (int) $request['id'] ) ) {
		return new WP_Error( 'not_found', 'Conversation not found.', [ 'status' => 404 ] );
	}
	return [ 'draft' => CaptainCore\Chat::draft( (int) $request['id'] ) ];
}

function captaincore_chat_draft_save_func( WP_REST_Request $request ) {
	return CaptainCore\Chat::save_draft( get_current_user_id(), (int) $request['id'], (array) ( $request->get_json_params() ?: $request->get_body_params() ), $request->get_file_params()['files'] ?? [] );
}

function captaincore_chat_draft_delete_func( WP_REST_Request $request ) {
	return CaptainCore\Chat::discard_draft( get_current_user_id(), (int) $request['id'] );
}

function captaincore_chat_draft_attachments_add_func( WP_REST_Request $request ) {
	return CaptainCore\Chat::add_draft_attachments( get_current_user_id(), (int) $request['id'], $request->get_file_params()['files'] ?? [] );
}

function captaincore_chat_draft_attachment_delete_func( WP_REST_Request $request ) {
	return CaptainCore\Chat::remove_draft_attachment( get_current_user_id(), (int) $request['id'], (int) $request['attachment_id'] );
}

function captaincore_chat_update_func( WP_REST_Request $request ) {
	return CaptainCore\Chat::update( get_current_user_id(), (int) $request['id'], (array) $request->get_json_params() );
}

function captaincore_chat_message_func( WP_REST_Request $request ) {
	$result = CaptainCore\Chat::post_message( get_current_user_id(), (int) $request['id'], (array) ( $request->get_json_params() ?: $request->get_body_params() ), $request->get_file_params()['files'] ?? [] );
	return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 201 );
}

function captaincore_chat_read_func( WP_REST_Request $request ) {
	$p      = (array) $request->get_json_params();
	$result = ! empty( $p['unread'] )
		? CaptainCore\Chat::mark_unread( get_current_user_id(), (int) $request['id'] )
		: CaptainCore\Chat::mark_read( get_current_user_id(), (int) $request['id'], (int) ( $p['message_id'] ?? 0 ) );
	return is_wp_error( $result ) ? $result : new WP_REST_Response( null, 204 );
}

function captaincore_chat_react_func( WP_REST_Request $request ) {
	$p = (array) $request->get_json_params();
	return CaptainCore\Chat::react( get_current_user_id(), (int) $request['id'], (string) ( $p['e'] ?? '' ), ! isset( $p['on'] ) || ! empty( $p['on'] ) );
}

function captaincore_chat_edit_func( WP_REST_Request $request ) {
	$p = (array) $request->get_json_params();
	return CaptainCore\Chat::edit_message( get_current_user_id(), (int) $request['id'], $p['body'] ?? $request['body'] );
}

function captaincore_chat_revisions_func( WP_REST_Request $request ) {
	return CaptainCore\Chat::revisions( get_current_user_id(), (int) $request['id'] );
}

function captaincore_chat_attachment_func( WP_REST_Request $request ) {
	return CaptainCore\Chat::send_attachment( get_current_user_id(), (int) $request['id'], ! empty( $request['download'] ) );
}

function captaincore_chat_thumb_func( WP_REST_Request $request ) {
	return CaptainCore\Chat::send_thumb( (int) $request['id'], (string) $request['sig'] );
}

function captaincore_chat_thumb_save_func( WP_REST_Request $request ) {
	$files = $request->get_file_params();
	return CaptainCore\Chat::save_thumb( get_current_user_id(), (int) $request['id'], $files['thumb'] ?? null );
}

function captaincore_ai_relay_state_func( WP_REST_Request $request ) {
	$user_id = get_current_user_id();
	return [
		'cards'           => CaptainCore\AiRelay::cards( $user_id ),
		'staged'          => array_values( array_map( function ( $f ) {
			return [ 'id' => $f['id'], 'name' => $f['name'], 'size' => (int) $f['size'] ];
		}, CaptainCore\AiRelay::staged( $user_id ) ) ),
		'billing_missing' => captaincore_billing_address_missing( $user_id ),
		'open_project'    => (bool) CaptainCore\AiRelay::open_project( $user_id ),
	];
}

function captaincore_ai_relay_signup_func( WP_REST_Request $request ) {
	return CaptainCore\AiRelay::signup_start(
		$request->get_param( 'email' ),
		$request->get_param( 'name' ),
		$request->get_param( 'turnstile' )
	);
}

function captaincore_ai_relay_signup_finish_func( WP_REST_Request $request ) {
	return CaptainCore\AiRelay::signup_finish( $request->get_param( 'token' ), $request->get_param( 'password' ) );
}

function captaincore_ai_relay_file_add_func( WP_REST_Request $request ) {
	$files = $request->get_file_params();
	return CaptainCore\AiRelay::stage_file( get_current_user_id(), $files['file'] ?? null );
}

function captaincore_ai_relay_file_delete_func( WP_REST_Request $request ) {
	return CaptainCore\AiRelay::unstage_file( get_current_user_id(), $request['id'] );
}

function captaincore_ai_relay_projects_func( WP_REST_Request $request ) {
	return CaptainCore\AiRelay::projects_for( get_current_user_id() );
}

function captaincore_ai_relay_project_func( WP_REST_Request $request ) {
	return CaptainCore\AiRelay::project( get_current_user_id(), (int) $request['id'] );
}

function captaincore_ai_relay_project_update_func( WP_REST_Request $request ) {
	return CaptainCore\AiRelay::update_project( get_current_user_id(), (int) $request['id'], (array) $request->get_json_params() );
}

function captaincore_ai_relay_message_func( WP_REST_Request $request ) {
	return CaptainCore\AiRelay::post_message( get_current_user_id(), (int) $request['id'], $request->get_param( 'body' ), (array) $request->get_param( 'files' ), (bool) $request->get_param( 'internal' ) );
}

function captaincore_ai_relay_create_site_func( WP_REST_Request $request ) {
	return CaptainCore\AiRelay::create_site( get_current_user_id(), (int) $request['id'], (array) $request->get_json_params() );
}

function captaincore_ai_relay_launch_func( WP_REST_Request $request ) {
	return CaptainCore\AiRelay::launch( get_current_user_id(), (int) $request['id'] );
}

function captaincore_ai_relay_file_download_func( WP_REST_Request $request ) {
	return CaptainCore\AiRelay::send_file( get_current_user_id(), (int) $request['id'], (string) $request['file'], ! empty( $request['inline'] ), (string) $request->get_header( 'range' ) );
}

function captaincore_ai_relay_submit_func( WP_REST_Request $request ) {
	return CaptainCore\AiRelay::submit( get_current_user_id(), [
		'mode'      => $request->get_param( 'mode' ),
		'url'       => $request->get_param( 'url' ),
		'notes'     => $request->get_param( 'notes' ),
		'site_name' => $request->get_param( 'site_name' ),
		'billing'   => (array) $request->get_param( 'billing' ),
		'source_id' => $request->get_param( 'source_id' ),
	] );
}

function captaincore_site_requests_back_func( WP_REST_Request $request ) {
	$user    = new CaptainCore\User;
	$value   = (object) $request->get_param( 'request' );
	$user->back_request_site( $value );
	return $user->fetch_requested_sites();
}

function captaincore_site_requests_continue_func( WP_REST_Request $request ) {
	$user  = new CaptainCore\User;
	$value = (object) $request->get_param( 'request' );
	$user->continue_request_site( $value );
	return $user->fetch_requested_sites();
}

function captaincore_site_requests_update_func( WP_REST_Request $request ) {
	$user  = new CaptainCore\User;
	$value = (object) $request->get_param( 'request' );
	$user->update_request_site( $value );
	return $user->fetch_requested_sites();
}

function captaincore_site_requests_delete_func( WP_REST_Request $request ) {
	$user  = new CaptainCore\User;
	$value = (object) $request->get_param( 'request' );
	$user->delete_request_site( $value );
	return $user->fetch_requested_sites();
}

function captaincore_configurations_save_global_func( WP_REST_Request $request ) {
	$value = (object) $request->get_json_params();
	if ( isset( $value->dns_introduction ) ) {
		$value->dns_introduction = str_replace( "\'", "'", $value->dns_introduction );
	}
	update_site_option( 'captaincore_configurations', json_encode( $value ) );
	( new CaptainCore\Configurations )->sync();
	return "Global configurations updated.";
}

function captaincore_defaults_save_global_func( WP_REST_Request $request ) {
	$value = $request->get_json_params();
	update_site_option( 'captaincore_defaults', json_encode( $value ) );
	( new CaptainCore\Defaults )->sync();
	return "Global defaults updated.";
}

// Phase 7: Site Detail & Admin callbacks

function captaincore_sites_stats_share_func( WP_REST_Request $request ) {
	$site_id        = $request['id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	$fathom_id      = $request->get_param( 'fathom_id' );
	$sharing        = $request->get_param( 'sharing' );
	$share_password = $request->get_param( 'share_password' );
	( new CaptainCore\Site( $site_id ) )->stats_sharing( $fathom_id, $sharing, $share_password );
	return [ 'success' => true ];
}

function captaincore_extract_stats_token( WP_REST_Request $request ) {
	$auth = trim( (string) $request->get_header( 'authorization' ) );
	if ( preg_match( '/^Bearer\s+(ccst_[a-f0-9]{32,128})$/i', $auth, $m ) ) {
		return $m[1];
	}
	$alt = trim( (string) $request->get_header( 'x-captaincore-stats-token' ) );
	if ( preg_match( '/^(ccst_[a-f0-9]{32,128})$/i', $alt, $m ) ) {
		return $m[1];
	}
	return '';
}

function captaincore_verify_site_stats_token( $site_id, WP_REST_Request $request ) {
	$raw = captaincore_extract_stats_token( $request );
	if ( $raw === '' ) {
		return false;
	}
	$site = CaptainCore\Sites::get( (int) $site_id );
	if ( ! $site || ( $site->status ?? '' ) !== 'active' ) {
		return false;
	}
	$details = json_decode( (string) ( $site->details ?? '' ) );
	$stored  = is_object( $details ) && ! empty( $details->stats_token->hash ) ? (string) $details->stats_token->hash : '';
	if ( $stored === '' ) {
		return false;
	}
	return hash_equals( $stored, hash( 'sha256', $raw ) );
}

function captaincore_stats_read_permission_check( WP_REST_Request $request ) {
	if ( is_user_logged_in() ) {
		return true;
	}
	return captaincore_verify_site_stats_token( (int) $request['id'], $request );
}

function captaincore_verify_stats_read_access( $site_id, WP_REST_Request $request ) {
	if ( is_user_logged_in() && captaincore_verify_permissions( $site_id ) ) {
		return true;
	}
	return captaincore_verify_site_stats_token( (int) $site_id, $request );
}

function captaincore_sites_stats_token_get_func( WP_REST_Request $request ) {
	$site_id = (int) $request['id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	$site = CaptainCore\Sites::get( $site_id );
	if ( ! $site ) {
		return new WP_Error( 'not_found', 'Site not found.', [ 'status' => 404 ] );
	}
	$details = json_decode( (string) ( $site->details ?? '' ) );
	$meta    = is_object( $details ) && ! empty( $details->stats_token->hash ) ? $details->stats_token : null;
	return [
		'configured' => (bool) $meta,
		'hint'       => $meta ? (string) ( $meta->hint ?? '' ) : '',
		'created_at' => $meta ? (string) ( $meta->created_at ?? '' ) : '',
	];
}

function captaincore_sites_stats_token_create_func( WP_REST_Request $request ) {
	$site_id = (int) $request['id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	$site = CaptainCore\Sites::get( $site_id );
	if ( ! $site ) {
		return new WP_Error( 'not_found', 'Site not found.', [ 'status' => 404 ] );
	}
	$raw        = 'ccst_' . bin2hex( random_bytes( 24 ) );
	$hint       = 'ccst_…' . substr( $raw, -4 );
	$created_at = gmdate( 'Y-m-d H:i:s' );

	$details = json_decode( (string) ( $site->details ?? '' ) );
	if ( ! is_object( $details ) ) {
		$details = new stdClass();
	}
	$rotated = ! empty( $details->stats_token->hash );
	$details->stats_token = (object) [
		'hash'       => hash( 'sha256', $raw ),
		'hint'       => $hint,
		'created_at' => $created_at,
		'created_by' => get_current_user_id(),
	];
	CaptainCore\Sites::update( [ 'details' => wp_json_encode( $details ) ], [ 'site_id' => $site_id ] );

	CaptainCore\ActivityLog::log(
		'updated',
		'site',
		$site_id,
		$site->name,
		$rotated ? 'Rotated read-only stats token' : 'Generated read-only stats token',
		[ 'hint' => $hint ],
		$site->customer_id ? (int) $site->customer_id : null
	);

	return [
		'configured' => true,
		'token'      => $raw,
		'hint'       => $hint,
		'created_at' => $created_at,
	];
}

function captaincore_sites_stats_token_delete_func( WP_REST_Request $request ) {
	$site_id = (int) $request['id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	$site = CaptainCore\Sites::get( $site_id );
	if ( ! $site ) {
		return new WP_Error( 'not_found', 'Site not found.', [ 'status' => 404 ] );
	}
	$details = json_decode( (string) ( $site->details ?? '' ) );
	if ( is_object( $details ) && isset( $details->stats_token ) ) {
		unset( $details->stats_token );
		CaptainCore\Sites::update( [ 'details' => wp_json_encode( $details ) ], [ 'site_id' => $site_id ] );
		CaptainCore\ActivityLog::log(
			'updated',
			'site',
			$site_id,
			$site->name,
			'Revoked read-only stats token',
			[],
			$site->customer_id ? (int) $site->customer_id : null
		);
	}
	return [
		'configured' => false,
		'revoked'    => true,
	];
}

function captaincore_sites_stats_func( WP_REST_Request $request ) {
	$site_id    = $request['id'];
	if ( ! captaincore_verify_stats_read_access( $site_id, $request ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	$from_at     = $request->get_param( 'from_at' );
	$to_at       = $request->get_param( 'to_at' );
	$before      = ! empty( $from_at ) ? strtotime( $from_at ) : '';
	$after       = ! empty( $to_at ) ? strtotime( $to_at ) : '';
	$grouping    = strtolower( $request->get_param( 'grouping' ) ?? '' );
	$fathom_id   = $request->get_param( 'fathom_id' );
	$environment = $request->get_param( 'environment' ) ?: 'production';
	$response    = ( new CaptainCore\Site( $site_id ) )->stats( $environment, $before, $after, $grouping, $fathom_id );
	if ( is_wp_error( $response ) ) {
		$data   = $response->get_error_data();
		$status = is_array( $data ) && ! empty( $data['status'] ) ? (int) $data['status'] : 400;
		return new WP_Error( $response->get_error_code() ?: 'stats_error', $response->get_error_message(), [ 'status' => $status ] );
	}
	return $response;
}

function captaincore_sites_stats_top_pages_func( WP_REST_Request $request ) {
	$site_id = $request['id'];
	if ( ! captaincore_verify_stats_read_access( $site_id, $request ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	$from_at     = $request->get_param( 'from_at' );
	$to_at       = $request->get_param( 'to_at' );
	$before      = ! empty( $from_at ) ? strtotime( $from_at ) : '';
	$after       = ! empty( $to_at ) ? strtotime( $to_at ) : '';
	$limit       = (int) ( $request->get_param( 'limit' ) ?: 10 );
	$environment = $request->get_param( 'environment' ) ?: 'production';
	$fathom_id   = $request->get_param( 'fathom_id' ) ?: '';
	return ( new CaptainCore\Site( $site_id ) )->top_pages( $environment, $before, $after, $limit, $fathom_id );
}

function captaincore_sites_stats_top_referrers_func( WP_REST_Request $request ) {
	$site_id = $request['id'];
	if ( ! captaincore_verify_stats_read_access( $site_id, $request ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	$from_at     = $request->get_param( 'from_at' );
	$to_at       = $request->get_param( 'to_at' );
	$before      = ! empty( $from_at ) ? strtotime( $from_at ) : '';
	$after       = ! empty( $to_at ) ? strtotime( $to_at ) : '';
	$limit       = (int) ( $request->get_param( 'limit' ) ?: 10 );
	$environment = $request->get_param( 'environment' ) ?: 'production';
	$fathom_id   = $request->get_param( 'fathom_id' ) ?: '';
	return ( new CaptainCore\Site( $site_id ) )->top_referrers( $environment, $before, $after, $limit, $fathom_id );
}

function captaincore_accounts_update_func( WP_REST_Request $request ) {
	$account_id = $request['id'];
	$user       = new CaptainCore\User;
	$account    = (object) $request->get_param( 'account' );
	if ( ! $user->verify_account_owner( $account_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	// Partial-safe: only write the keys the payload carries — a name-only
	// rename must not null out billing_user_id (v1 always sends both).
	$update = [];
	if ( isset( $account->name ) && trim( (string) $account->name ) !== '' ) {
		// The account name is set by the billing contact and then rendered in
		// staff emails and notices, so store it as text rather than markup.
		$update['name'] = sanitize_text_field( trim( (string) $account->name ) );
	}
	if ( isset( $account->billing_user_id ) ) {
		// Has to name a real member of THIS account. It was written through
		// unvalidated, so an owner could point it at any user id in the fleet
		// (or none), and Accounts::list() reads it to decide who is shown the
		// account's outstanding invoice count.
		$candidate = (int) $account->billing_user_id;
		if ( $candidate > 0 && ! $user->is_admin() && empty( ( new CaptainCore\AccountUser )->where( [ "user_id" => $candidate, "account_id" => $account_id ] ) ) ) {
			return new WP_Error( 'invalid_billing_user', 'That user is not a member of this account.', [ 'status' => 400 ] );
		}
		$update['billing_user_id'] = $candidate;
	}
	if ( ! empty( $update ) ) {
		( new CaptainCore\Accounts )->update( $update, [ "account_id" => $account_id ] );
		( new CaptainCore\Account( $account_id ) )->sync();
	}
	return $account;
}

function captaincore_domains_update_account_func( WP_REST_Request $request ) {
	$domain_id   = $request['id'];
	$account_ids = $request->get_param( 'account_ids' );
	$provider_id = $request->get_param( 'provider_id' );
	( new CaptainCore\Domain( $domain_id ) )->assign_accounts( $account_ids );
	CaptainCore\Domains::update( [ "provider_id" => $provider_id ], [ "domain_id" => $domain_id ] );
	return [ 'success' => true ];
}

function captaincore_sites_timeline_func( WP_REST_Request $request ) {
	$site_id = $request['id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	return ( new CaptainCore\Site( $site_id ) )->process_logs();
}

function captaincore_accounts_delete_func( WP_REST_Request $request ) {
	$account_id = $request['id'];
	captaincore_run_background_command( "account delete $account_id" );
	$account = new CaptainCore\Account( $account_id, true );
	$account->delete();
	return [ 'success' => true ];
}

function captaincore_sites_snapshot_link_func( WP_REST_Request $request ) {
	$site_id     = $request['id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	$snapshot_id = $request['snapshot_id'];

	// Confirm the snapshot belongs to this site — verifying only the site_id
	// would otherwise let a caller mint a download token for any tenant's backup.
	$snapshot = ( new CaptainCore\Snapshots )->get( $snapshot_id );
	if ( ! $snapshot || (int) $snapshot->site_id !== (int) $site_id ) {
		return new WP_Error( 'not_found', 'Snapshot not found for this site.', [ 'status' => 404 ] );
	}

	// Keep a link that still works, and give it another 24 hours. Minting a
	// new token every time broke the links already handed out (another tab,
	// the "snapshot ready" email, a script asking twice), which then failed
	// with "Invalid Token".
	$in_24hrs    = date( "Y-m-d H:i:s", strtotime( date( "Y-m-d H:i:s" ) . "+24 hours" ) );
	$current     = (string) ( $snapshot->token ?? '' );
	$still_good  = $current !== '' && ! empty( $snapshot->expires_at ) && strtotime( (string) $snapshot->expires_at ) > time();
	$token       = $still_good ? $current : bin2hex( openssl_random_pseudo_bytes( 16 ) );
	( new CaptainCore\Snapshots )->update( [
		"token"      => $token,
		"expires_at" => $in_24hrs,
	], [
		"snapshot_id" => $snapshot_id,
	] );
	return [
		"token"      => $token,
		"expires_at" => $in_24hrs,
	];
}

function captaincore_sites_update_settings_func( WP_REST_Request $request ) {
	$site_id     = $request['id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	$environment = $request->get_param( 'environment' );
	$value       = $request->get_param( 'value' );
	$environment_update = [
		'updates_enabled'         => $value['updates_enabled'],
		'updates_exclude_themes'  => implode( ",", $value['updates_exclude_themes'] ?? [] ),
		'updates_exclude_plugins' => implode( ",", $value['updates_exclude_plugins'] ?? [] ),
		'updated_at'              => date( "Y-m-d H:i:s" ),
	];
	$environment_id = ( new CaptainCore\Site( $site_id ) )->fetch_environment_id( $environment );
	( new CaptainCore\Environments )->update( $environment_update, [ "environment_id" => $environment_id ] );
	$token = CaptainCore\Run::task( "site sync $site_id" );
	return $token;
}

function captaincore_sites_update_fathom_func( WP_REST_Request $request ) {
	$site_id     = $request['id'];
	$environment = $request->get_param( 'environment' );
	$value       = $request->get_param( 'value' );
	$data        = (object) $value;

	$fetch = ( new CaptainCore\Site( $site_id ) )->get();
	$site  = $fetch->site;

	// Append environment if needed
	if ( $environment == "Staging" ) {
		$site = "{$site}-staging";
	}

	$time_now       = date( "Y-m-d H:i:s" );
	$environment_id = ( new CaptainCore\Site( $site_id ) )->fetch_environment_id( $environment );
	$env            = ( new CaptainCore\Environments )->get( $environment_id );
	( new CaptainCore\Environments )->update( [ 'fathom' => json_encode( $data->fathom_lite ) ], [ "environment_id" => $env->environment_id ] );

	$details         = ( isset( $env->details ) ? json_decode( $env->details ) : (object) [] );
	$details->fathom = $data->fathom;
	( new CaptainCore\Environments )->update( [
		"details"    => json_encode( $details ),
		"updated_at" => $time_now,
	], [ "environment_id" => $env->environment_id ] );

	( new CaptainCore\Site( $site_id ) )->sync();

	$token = CaptainCore\Run::task( "stats-deploy $site" );
	return $token;
}

function captaincore_sites_update_mailgun_func( WP_REST_Request $request ) {
	$site_id = $request['id'];
	$value   = $request->get_param( 'value' );
	$site    = new CaptainCore\Site( $site_id );
	$site->update_mailgun( $value );
	return [ 'success' => true ];
}

function captaincore_accounts_update_plan_func( WP_REST_Request $request ) {
	$account_id = $request['id'];
	$plan       = $request->get_param( 'plan' );
	( new CaptainCore\Accounts )->update_plan( $plan, $account_id );
	return [ 'success' => true ];
}

// Phase 8: Site Install/CLI Operations callbacks

function captaincore_jobs_get_func( WP_REST_Request $request ) {
	$job_id = $request['id'];

	// Disable https when debug enabled
	if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
		add_filter( 'https_ssl_verify', '__return_false' );
	}

	$data = [
		'timeout' => 45,
		'headers' => [
			'Content-Type' => 'application/json; charset=utf-8',
			'token'        => captaincore_get_cli_token(),
		],
		'method' => 'GET',
	];

	$response = wp_remote_get( captaincore_cli_address() . "/task/{$job_id}", $data );
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'request_failed', $response->get_error_message(), [ 'status' => 500 ] );
	}
	$response = json_decode( $response["body"] );

	// A finished job carries its output whether it succeeded or failed.
	if ( $response && in_array( $response->Status, [ "Completed", "Failed" ], true ) ) {
		return [
			"response" => $response->Response,
			"status"   => strtolower( $response->Status ),
			"job_id"   => $job_id,
		];
	}

	$status = ( $response && isset( $response->Status ) ) ? strtolower( $response->Status ) : 'unknown';
	return [ "status" => $status, "job_id" => $job_id ];
}

function captaincore_sites_cli_func( WP_REST_Request $request ) {
	global $wpdb;

	$post_id     = $request->get_param( 'post_id' );
	$cmd         = $request->get_param( 'command' );
	$value       = $request->get_param( 'value' );
	$version     = $request->get_param( 'version' );
	$commit      = $request->get_param( 'commit' );
	$hash        = $request->get_param( 'hash' );
	$arguments   = $request->get_param( 'arguments' );
	$filters     = $request->get_param( 'filters' );
	$addon_type  = $request->get_param( 'addon_type' );
	$date        = $request->get_param( 'date' );
	$name        = $request->get_param( 'name' );
	$environment = $request->get_param( 'environment' ) ?: '';
	$backup_id   = $request->get_param( 'backup_id' );
	$link        = $request->get_param( 'link' );
	$background  = $request->get_param( 'background' );
	$notes       = $request->get_param( 'notes' );
	$subject     = $request->get_param( 'subject' ) ?: '';
	$status_msg  = $request->get_param( 'status_msg' ) ?: '';
	$action_text = $request->get_param( 'action_text' ) ?: '';

	// Handle array of post_ids
	$post_ids = null;
	if ( is_array( $post_id ) ) {
		$post_ids = [];
		foreach ( $post_id as $id ) {
			if ( ! captaincore_verify_permissions( intval( $id ) ) ) {
				return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
			}
			$post_ids[] = intval( $id );
		}
		$post_id = $post_ids[0];
	} else {
		$post_id = intval( $post_id );
		if ( ! captaincore_verify_permissions( $post_id ) ) {
			return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
		}
	}

	// Hard delete is ADMIN ONLY here for the same reason it is on
	// DELETE /sites/{id} - verify_permissions() only proves the caller owns the
	// site, and this dispatches the same CLI `site delete`. Customers request
	// removal instead, which queues it for an operator after the final backup.
	if ( $cmd === 'remove' && ! ( new CaptainCore\User )->is_admin() ) {
		return new WP_Error( 'permission_denied', 'Only administrators can delete a site. Request removal instead.', [ 'status' => 403 ] );
	}

	$fetch    = (object) ( new CaptainCore\Site( $post_id ) )->get();
	$site     = $fetch->site;
	$provider = $fetch->provider;
	$domain   = $fetch->name;

	// Append environment if needed
	if ( $environment == "Staging" ) {
		$site = "{$site}-staging";
	}

	// Append provider if exists
	if ( $provider != '' ) {
		$site = $site . '@' . $provider;
	}

	// $sites is the list of site identifiers as discrete argv elements (a single
	// site by default, multiple for bulk operations).
	$sites = [ $site ];

	// If many sites, fetch their names
	if ( ! empty( $post_ids ) && is_array( $post_ids ) ) {
		$site_names = [];
		foreach ( $post_ids as $id ) {
			$fetch_site = ( new CaptainCore\Site( $id ) );
			$site_name  = $fetch_site->get()->site;

			if ( $environment == "Production" || $environment == "Both" ) {
				$site_names[] = $site_name;
			}

			$address_staging = $fetch_site->environments()[1]->address;

			if ( isset( $address_staging ) && $address_staging != "" ) {
				if ( $environment == "Staging" || $environment == "Both" ) {
					$site_names[] = "{$site_name}-staging";
				}
			}
		}
		$site  = implode( " ", $site_names );
		$sites = $site_names;
	}

	$run_in_background_silent = false;
	$run_in_background        = false;
	$command                  = '';   // legacy string fallback (debug only)
	$args                     = null; // new argv protocol — discrete elements, no escaping needed
	$payload                  = '';   // structured payload blob (replaces inline --payload=)

	if ( $background ) {
		$run_in_background = true;
	}
	if ( $cmd == 'new' ) {
		$args = [ 'site', 'sync', (string) $post_id, '--update-extras' ];
		$run_in_background = true;
	}
	if ( $cmd == 'deploy-defaults' ) {
		$args = array_merge( [ 'site', 'deploy-defaults' ], $sites );
		$run_in_background = true;
		// Provider-side defaults the CLI cannot reach: MyKinsta access.
		if ( ( new CaptainCore\User )->is_admin() ) {
			foreach ( $post_ids ?: [ $post_id ] as $share_site_id ) {
				CaptainCore\Providers\Kinsta::share_site_access( $share_site_id );
			}
		}
	}
	if ( $cmd == 'update' ) {
		$args = [ 'site', 'sync', (string) $post_id ];
		$run_in_background = true;
	}
	if ( $cmd == 'update-wp' ) {
		$args = array_merge( [ 'update' ], $sites );
		$run_in_background = true;
	}
	if ( $cmd == 'users-fetch' ) {
		$args = array_merge( [ 'ssh' ], $sites, [ '--command=wp user list --format=json' ] );
		$run_in_background = true;
		if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
			$args    = null;
			$command = CAPTAINCORE_DEBUG_MOCK_USERS;
		}
	}
	if ( $cmd == 'copy' ) {
		if ( captaincore_verify_permissions( $value ) ) {
			$current_user = wp_get_current_user();
			$email        = $current_user->user_email;
			$run_in_background = true;
			$site_destination = get_field( 'site', $value );
			$args = array_merge( [ 'copy' ], $sites, [ $site_destination, '--email=' . $email ] );
		}
	}
	if ( $cmd == 'migrate' ) {
		$run_in_background = true;
		// Keep urlencode so the migrate script receives the same value it always has.
		$args = array_merge( [ 'ssh' ], $sites, [ '--script=migrate', '--', '--url=' . urlencode( $value ) ] );
		if ( $request->get_param( 'update_urls' ) == "true" ) {
			$args[] = '--update-urls';
		}
	}
	if ( $cmd == 'recipe' ) {
		$run_in_background = true;
		// Recipes::list() withholds other users' private recipes, so running one
		// by id needs the same access test /run/code applies: public, own, or admin.
		$recipe = CaptainCore\Recipes::get( intval( $value ) );
		if ( ! captaincore_verify_recipe_permissions( [ $value ] ) ) {
			return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
		}
		$args = array_merge( [ 'ssh' ], $sites, [ '--recipe=' . intval( $value ) ] );
		CaptainCore\ProcessLog::insert( $recipe->title, $post_id );
	}
	if ( $cmd == 'launch' ) {
		$run_in_background = true;
		$args = array_merge( [ 'ssh' ], $sites, [ '--script=launch', '--', '--domain=' . $value ] );
	}
	if ( $cmd == 'reset-permissions' ) {
		$run_in_background = true;
		$args = array_merge( [ 'ssh' ], $sites, [ '--script=reset-permissions' ] );
		CaptainCore\ProcessLog::insert( "Reset file permissions", $post_id );
	}
	if ( $cmd == 'apply-https' ) {
		$run_in_background = true;
		$args = array_merge( [ 'ssh' ], $sites, [ '--script=apply-https' ] );
		CaptainCore\ProcessLog::insert( "Updated internal urls to HTTPS", $post_id );
	}
	if ( $cmd == 'apply-https-with-www' ) {
		$run_in_background = true;
		$args = array_merge( [ 'ssh' ], $sites, [ '--script=apply-https-with-www' ] );
		CaptainCore\ProcessLog::insert( "Updated internal urls to HTTPS with www", $post_id );
	}
	if ( $cmd == 'production-to-staging' ) {
		$run_in_background = true;
		$args = array_merge( [ 'site', 'copy-to-staging' ], $sites );
		if ( $value ) { $args[] = '--email=' . $value; }
	}
	if ( $cmd == 'staging-to-production' ) {
		$run_in_background = true;
		$args = array_merge( [ 'site', 'copy-to-production' ], $sites );
		if ( $value ) { $args[] = '--email=' . $value; }
	}
	if ( $cmd == 'scan-errors' ) {
		$run_in_background = true;
		$args = array_merge( [ 'scan-errors' ], $sites );
	}
	if ( $cmd == 'sync-data' ) {
		$run_in_background = true;
		$args = array_merge( [ 'sync-data' ], $sites );
	}
	if ( $cmd == 'remove' ) {
		$args = array_merge( [ 'site', 'delete' ], $sites );
	}
	if ( $cmd == 'quick_backup' ) {
		$run_in_background = true;
		$args = array_merge( [ 'quicksave', 'generate' ], $sites );
	}
	if ( $cmd == 'backup' ) {
		$run_in_background = true;
		$args = array_merge( [ 'backup', 'generate' ], $sites );
	}
	if ( $cmd == 'snapshot' ) {
		$run_in_background = true;
		$user_id = get_current_user_id();
		$args    = array_merge( [ 'snapshot', 'generate' ], $sites );
		if ( $value ) { $args[] = '--email=' . $value; }
		// Point-in-time: build the snapshot from this restic backup instead of a fresh one.
		if ( $backup_id ) {
			if ( ! is_string( $backup_id ) || ! preg_match( '/^[0-9a-f]{8,64}$/', $backup_id ) ) {
				return new WP_Error( 'invalid_backup_id', 'Invalid backup id.', [ 'status' => 400 ] );
			}
			$args[] = '--backup-id=' . $backup_id;
		}
		$args[] = '--user-id=' . $user_id;
		$args[] = '--notes=' . $notes;
		if ( $filters ) { $args[] = '--filter=' . implode( ",", $filters ); }
	}
	if ( $cmd == 'deactivate' ) {
		$run_in_background = true;
		$args = array_merge( [ 'deactivate' ], $sites, [
			'--name=' . $name,
			'--link=' . $link,
			'--subject=' . $subject,
			'--status=' . $status_msg,
			'--action=' . $action_text,
		] );
		CaptainCore\ProcessLog::insert( "Suspended website", $post_id );
	}
	if ( $cmd == 'activate' ) {
		$run_in_background = true;
		$args = array_merge( [ 'activate' ], $sites );
		CaptainCore\ProcessLog::insert( "Restored website", $post_id );
	}
	if ( $cmd == 'view_quicksave_changes' ) {
		$args = array_merge( [ 'quicksave', 'show-changes' ], $sites, [ $value ] );
	}
	if ( $cmd == 'run' ) {
		$code = base64_encode( (string) $value );
		if ( strlen( $code ) > 65536 ) {
			$args    = array_merge( [ 'run' ], $sites );
			$payload = $code;
		} else {
			$args = array_merge( [ 'run' ], $sites, [ '--code=' . $code ] );
		}
	}
	if ( $cmd == 'backup_download' ) {
		$run_in_background_silent = true;
		$value        = (object) $value;
		$current_user = wp_get_current_user();
		$email        = $current_user->user_email;
		$raw_files    = $value->files ?? [];
		$raw_dirs     = $value->directories ?? [];
		$files        = is_string( $raw_files ) ? json_decode( $raw_files ) : $raw_files;
		$directories  = is_string( $raw_dirs ) ? json_decode( $raw_dirs ) : $raw_dirs;
		// The blob travels in the structured "payload" field; the server writes
		// it to a file and appends --payload=<token> to the argv.
		$payload = base64_encode( json_encode( [
			"files"       => is_array( $files ) ? $files : [],
			"directories" => is_array( $directories ) ? $directories : [],
		] ) );
		$args = array_merge( [ 'backup', 'download' ], $sites, [ (string) ( $value->backup_id ?? '' ), '--email=' . $email ] );
	}
	if ( $cmd == 'manage' ) {
		$run_in_background = true;
		if ( is_int( $post_id ) ) {
			// $value selects the CaptainCore CLI subcommand, so it is matched
			// against a fixed set rather than split out of request text. Splitting
			// let a value carrying whitespace contribute extra argv tokens - including
			// further site targets - ahead of the ones just verified above.
			$subcommand = trim( (string) $value );
			if ( ! in_array( $subcommand, [ 'ssh' ], true ) ) {
				return new WP_Error( 'invalid_command', 'Unsupported manage command.', [ 'status' => 400 ] );
			}
			// Only --command (a WP-CLI or shell line run on the verified site).
			// Any flag name used to pass through, and `ssh --script=<path>` reads
			// a local file on the CLI server and pipes it into the site, so a
			// customer could stream the server's configs into their own site.
			// The input value passes raw (argv elements are never re-parsed).
			if ( ( $arguments['value'] ?? '' ) !== 'command' ) {
				return new WP_Error( 'invalid_command', 'Unsupported manage option.', [ 'status' => 400 ] );
			}
			$args = array_merge( [ $subcommand ], $sites, [ '--command=' . (string) $arguments['input'] ] );
		}
	}
	if ( $cmd == 'quicksave_file_diff' ) {
		$args = array_merge( [ 'quicksave', 'file-diff' ], $sites, [ $commit, $value, '--html' ] );
	}
	if ( $cmd == 'rollback' ) {
		$run_in_background = true;
		// $addon_type is a flag name (plugin/theme) — restrict to a safe charset.
		$addon_flag = preg_replace( '/[^a-z0-9_-]/i', '', (string) $addon_type );
		$args = array_merge( [ 'quicksave', 'rollback' ], $sites, [ $commit, '--version=' . $version, '--' . $addon_flag . '=' . $value ] );
	}
	if ( $cmd == 'quicksave_rollback' ) {
		$run_in_background = true;
		$args = array_merge( [ 'quicksave', 'rollback' ], $sites, [ $commit, '--version=' . $version, '--all' ] );
	}
	if ( $cmd == 'quicksave_file_restore' ) {
		$run_in_background = true;
		$args = array_merge( [ 'quicksave', 'rollback' ], $sites, [ $hash, '--version=this', '--file=' . $value ] );
	}

	if ( $args === null && empty( $command ) ) {
		return new WP_Error( 'invalid_command', 'Unknown command.', [ 'status' => 400 ] );
	}

	// The request body uses the new argv array when available, else the legacy
	// command string. Run::build_body() picks the right shape.
	$request_command = $args !== null ? $args : $command;

	// Disable https when debug enabled
	if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
		add_filter( 'https_ssl_verify', '__return_false' );
	}

	// Build the request body: new argv array when available, else legacy string.
	if ( is_array( $request_command ) ) {
		$body = [ "args" => array_values( $request_command ) ];
		if ( $payload !== '' ) {
			$body["payload"] = $payload;
		}
	} else {
		$body = [ "command" => $request_command ];
	}

	$data = [
		'timeout' => 45,
		'headers' => [
			'Content-Type' => 'application/json; charset=utf-8',
			'token'        => captaincore_get_cli_token(),
		],
		'body'        => wp_json_encode( $body ),
		'method'      => 'POST',
		'data_format' => 'body',
	];

	if ( $run_in_background_silent ) {
		$response = wp_remote_post( captaincore_cli_address() . "/run/background", $data );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'request_failed', $response->get_error_message(), [ 'status' => 500 ] );
		}
		$response = json_decode( $response["body"] );
		if ( $response && ! empty( $response->token ) ) {
			if ( ! empty( $response->task_id ) ) {
				( new CaptainCore\JobTokens )->insert( [
					'token'      => $response->token,
					'task_id'    => $response->task_id,
					'user_id'    => get_current_user_id(),
					'site_id'    => $post_id,
					'command'    => $cmd,
					'created_at' => current_time( 'mysql' ),
				] );
			}
			if ( captaincore_is_api_request( $request ) ) {
				return [ "status" => "queued", "token" => $response->token ];
			}
			return $response->token;
		}
		return '';
	}

	if ( $run_in_background ) {
		if ( captaincore_is_api_request( $request ) ) {
			$async = ! empty( $request->get_json_params()['async'] );
			if ( $async ) {
				$response = wp_remote_post( captaincore_cli_address() . "/run/background", $data );
				if ( is_wp_error( $response ) ) {
					return new WP_Error( 'request_failed', $response->get_error_message(), [ 'status' => 500 ] );
				}
				$response = json_decode( $response["body"] );
				if ( $response && $response->token ) {
					( new CaptainCore\JobTokens )->insert( [
						'token'      => $response->token,
						'task_id'    => $response->task_id,
						'user_id'    => get_current_user_id(),
						'site_id'    => $post_id,
						'command'    => $cmd,
						'created_at' => current_time( 'mysql' ),
					] );
					return [ "status" => "queued", "token" => $response->token ];
				}
				return new WP_Error( 'request_failed', 'No token returned.', [ 'status' => 500 ] );
			}

			$data['timeout'] = 300;
			$response = wp_remote_post( captaincore_cli_address() . "/run", $data );
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'request_failed', $response->get_error_message(), [ 'status' => 500 ] );
			}
			return [ "status" => "completed", "response" => $response["body"] ];
		}

		$response = wp_remote_post( captaincore_cli_address() . "/tasks", $data );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'request_failed', $response->get_error_message(), [ 'status' => 500 ] );
		}
		$response = json_decode( $response["body"] );
		if ( $response && $response->token ) {
			( new CaptainCore\JobTokens )->insert( [
				'token'      => $response->token,
				'task_id'    => $response->task_id,
				'user_id'    => get_current_user_id(),
				'site_id'    => $post_id,
				'command'    => $cmd,
				'created_at' => current_time( 'mysql' ),
			] );
			return $response->token;
		}
		return '';
	}

	// Foreground command
	$response = wp_remote_post( captaincore_cli_address() . "/run", $data );
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'request_failed', $response->get_error_message(), [ 'status' => 500 ] );
	}
	return $response["body"];
}

// Phase 9: Stragglers
function captaincore_requested_sites_func( WP_REST_Request $request ) {
	$user = new CaptainCore\User;
	return $user->fetch_requested_sites();
}

function captaincore_sites_update_func( WP_REST_Request $request ) {
	if ( ! ( new CaptainCore\User )->is_admin() ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}
	$value    = $request->get_param( 'value' );
	$site     = new CaptainCore\Site( $value["site_id"] );
	$response = $site->update( $value );
	$site->sync();
	return $response;
}

function captaincore_site_accounts_update_func( WP_REST_Request $request ) {
	$site_id = intval( $request['id'] );
	$current = ( new CaptainCore\Sites )->get( $site_id );
	if ( empty( $current ) ) {
		return new WP_Error( 'not_found', 'Site not found', [ 'status' => 404 ] );
	}
	$customer_id = $request->get_param( 'customer_id' );
	$account_id  = $request->get_param( 'account_id' );
	$shared_with = $request->get_param( 'shared_with' );
	$customer_id = empty( $customer_id ) ? "" : intval( $customer_id );
	$account_id  = empty( $account_id ) ? $current->account_id : intval( $account_id );
	$shared_with = is_array( $shared_with ) ? array_map( 'intval', $shared_with ) : [];

	$account_id_previous = $current->account_id;

	( new CaptainCore\Sites )->update( [
		'account_id'  => $account_id,
		'customer_id' => $customer_id,
		'updated_at'  => date( "Y-m-d H:i:s" ),
	], [ 'site_id' => $site_id ] );

	// Same dedup as Site::update() — the customer & billing accounts live on
	// the site row, never in the AccountSite pivot.
	$shared_with_ids = [];
	foreach ( $shared_with as $shared_account_id ) {
		if ( $shared_account_id == $customer_id || $shared_account_id == $account_id ) {
			continue;
		}
		$shared_with_ids[] = $shared_account_id;
	}

	$site = new CaptainCore\Site( $site_id );
	$site->assign_accounts( $shared_with_ids );

	CaptainCore\ActivityLog::log( 'updated', 'site', $site_id, $current->name, "Updated account assignments for site {$current->name}", [], $customer_id ? $customer_id : null );

	if ( ! empty( $account_id_previous ) ) {
		( new CaptainCore\Account( $account_id_previous, true ) )->calculate_totals();
	}
	if ( ! empty( $account_id ) && $account_id != $account_id_previous ) {
		( new CaptainCore\Account( $account_id, true ) )->calculate_totals();
	}

	return [
		'response'    => 'Successfully updated site accounts',
		'site'        => $site->fetch(),
		'shared_with' => $site->shared_with(),
	];
}

function captaincore_site_identity_update_func( WP_REST_Request $request ) {
	$site_id = intval( $request['id'] );
	$current = ( new CaptainCore\Sites )->get( $site_id );
	if ( empty( $current ) ) {
		return new WP_Error( 'not_found', 'Site not found', [ 'status' => 404 ] );
	}
	$name     = sanitize_text_field( (string) $request->get_param( 'name' ) );
	$provider = sanitize_text_field( (string) $request->get_param( 'provider' ) );
	$key      = $request->get_param( 'key' );
	if ( empty( $name ) ) {
		return new WP_Error( 'missing_name', 'Domain name is required', [ 'status' => 400 ] );
	}
	$details = json_decode( $current->details );
	if ( ! is_object( $details ) ) {
		$details = (object) [];
	}
	if ( $key !== null ) {
		$details->key = empty( $key ) ? null : intval( $key );
	}
	$update = [
		'name'       => $name,
		'provider'   => $provider ? $provider : $current->provider,
		'updated_at' => date( "Y-m-d H:i:s" ),
		'details'    => json_encode( $details ),
	];
	// Which Kinsta account (provider row) holds the site, for a site moved
	// between Kinsta companies. Kinsta keeps the site's id through a transfer,
	// so only the row changes; the new account must be able to see the site.
	$provider_id = $request->get_param( 'provider_id' );
	$moved_to    = null;
	if ( $provider_id !== null && (int) $provider_id !== (int) $current->provider_id && $update['provider'] === 'kinsta' ) {
		$row = CaptainCore\Providers::get( (int) $provider_id );
		if ( empty( $row ) || $row->provider !== 'kinsta' ) {
			return new WP_Error( 'bad_provider', 'That Kinsta account does not exist.', [ 'status' => 400 ] );
		}
		if ( ! empty( $current->provider_site_id ) ) {
			CaptainCore\Providers\Kinsta::use_provider( $row->provider_id );
			$found = CaptainCore\Remote\Kinsta::get( "sites/{$current->provider_site_id}" );
			if ( empty( $found->site ) ) {
				return new WP_Error( 'not_in_account', "Kinsta can't find this site in {$row->name}. Transfer it there at Kinsta first.", [ 'status' => 400 ] );
			}
		}
		$update['provider_id'] = (int) $row->provider_id;
		$moved_to              = $row->name;
	}
	( new CaptainCore\Sites )->update( $update, [ 'site_id' => $site_id ] );
	$customer = $current->customer_id ? $current->customer_id : null;
	CaptainCore\ActivityLog::log( 'updated', 'site', $site_id, $name, "Updated site details for {$name}", [], $customer );
	if ( $moved_to ) {
		$from = CaptainCore\Providers::get( (int) $current->provider_id );
		CaptainCore\ActivityLog::log( 'updated', 'site', $site_id, $name, "Moved {$name} to the {$moved_to} Kinsta account" . ( ! empty( $from->name ) ? " from {$from->name}" : '' ), [], $customer );
		CaptainCore\Providers\Kinsta::push_site_to_cli( $site_id );
	}
	return [
		'response' => 'Successfully updated site',
		'site'     => ( new CaptainCore\Site( $site_id ) )->fetch(),
	];
}

// Every Kinsta account (provider row) and whether it can see this site, so
// Edit site can show where a site lives after a transfer between Kinsta
// companies. Operators only; reads only.
function captaincore_site_kinsta_accounts_func( WP_REST_Request $request ) {
	$site = ( new CaptainCore\Sites )->get( intval( $request['id'] ) );
	if ( empty( $site ) ) {
		return new WP_Error( 'not_found', 'Site not found', [ 'status' => 404 ] );
	}
	$out = [];
	foreach ( CaptainCore\Providers::where( [ 'provider' => 'kinsta' ] ) as $row ) {
		$has = null;
		if ( ! empty( $site->provider_site_id ) ) {
			CaptainCore\Providers\Kinsta::use_provider( $row->provider_id );
			$found = CaptainCore\Remote\Kinsta::get( "sites/{$site->provider_site_id}" );
			$has   = ! empty( $found->site );
		}
		$out[] = [
			'provider_id' => (int) $row->provider_id,
			'name'        => $row->name,
			'house'       => (int) $row->user_id === 0,
			'current'     => (int) $row->provider_id === (int) $site->provider_id,
			'has_site'    => $has,
		];
	}
	return [ 'linked' => ! empty( $site->provider_site_id ), 'accounts' => $out ];
}

function captaincore_kinsta_links_audit_func( WP_REST_Request $request ) {
	return CaptainCore\KinstaLinks::audit();
}

function captaincore_kinsta_links_fix_accounts_func( WP_REST_Request $request ) {
	return CaptainCore\KinstaLinks::fix_accounts();
}

function captaincore_site_kinsta_link_func( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		$params = $request->get_params();
	}
	return CaptainCore\KinstaLinks::link_site( intval( $request['id'] ), $params );
}

function captaincore_site_environment_update_func( WP_REST_Request $request ) {
	$site_id = intval( $request['id'] );
	$env_id  = intval( $request['environment_id'] );
	$site    = new CaptainCore\Site( $site_id );
	$current = ( new CaptainCore\Sites )->get( $site_id );
	if ( empty( $current ) || ! in_array( $env_id, $site->environment_ids() ) ) {
		return new WP_Error( 'not_found', 'Environment not found for this site', [ 'status' => 404 ] );
	}
	// Whitelisted, partial update — only fields present in the payload are
	// written. Passwords are taken raw (sanitize_text_field would mangle
	// legitimate characters); the rest get standard sanitization.
	$update = [];
	foreach ( [ 'address', 'home_directory', 'home_url', 'username', 'database_username' ] as $field ) {
		$value = $request->get_param( $field );
		if ( $value !== null ) {
			$update[ $field ] = sanitize_text_field( (string) $value );
		}
	}
	foreach ( [ 'password', 'database_password' ] as $field ) {
		$value = $request->get_param( $field );
		if ( $value !== null ) {
			$update[ $field ] = (string) $value;
		}
	}
	$protocol = $request->get_param( 'protocol' );
	if ( $protocol !== null && in_array( $protocol, [ 'sftp', 'ssh', 'ftp' ], true ) ) {
		$update['protocol'] = $protocol;
	}
	$port = $request->get_param( 'port' );
	if ( $port !== null ) {
		$update['port'] = preg_replace( '/[^0-9]/', '', (string) $port );
	}
	$provider = $request->get_param( 'provider' );
	$start    = $request->get_param( 'start' );
	if ( $provider !== null || $start !== null ) {
		$env_row     = ( new CaptainCore\Environments )->get( $env_id );
		$env_details = ( $env_row && ! empty( $env_row->details ) ) ? json_decode( $env_row->details, true ) : [];
		if ( ! is_array( $env_details ) ) {
			$env_details = [];
		}
		if ( $provider !== null ) {
			$p = strtolower( trim( sanitize_text_field( (string) $provider ) ) );
			if ( $p === '' ) {
				unset( $env_details['provider'] );
			} elseif ( preg_match( '/^[a-z][a-z0-9_-]{0,29}$/', $p ) ) {
				$env_details['provider'] = $p;
			}
		}
		if ( $start !== null ) {
			$st = strtolower( trim( sanitize_text_field( (string) $start ) ) );
			if ( $st === 'plain' ) {
				$env_details['start'] = 'plain';
			} elseif ( $st === '' || $st === 'wordpress' ) {
				unset( $env_details['start'] );
			}
		}
		$update['details'] = wp_json_encode( $env_details );
	}
	if ( empty( $update ) ) {
		return new WP_Error( 'nothing_to_update', 'No recognized fields in payload', [ 'status' => 400 ] );
	}
	( new CaptainCore\Environments )->update( $update, [ 'environment_id' => $env_id ] );
	( new CaptainCore\Sites )->update( [ 'updated_at' => date( "Y-m-d H:i:s" ) ], [ 'site_id' => $site_id ] );
	$environment = ( new CaptainCore\Environments )->get( $env_id );
	CaptainCore\ActivityLog::log( 'updated', 'site', $site_id, $current->name, "Updated {$environment->environment} environment connection settings for {$current->name}", [], $current->customer_id ? $current->customer_id : null );
	return [ 'response' => 'Successfully updated environment' ];
}

function captaincore_site_environment_create_func( WP_REST_Request $request ) {
	$site_id = intval( $request['id'] );
	$current = ( new CaptainCore\Sites )->get( $site_id );
	if ( empty( $current ) ) {
		return new WP_Error( 'not_found', 'Site not found', [ 'status' => 404 ] );
	}
	// Passwords are taken raw — sanitize_text_field mangles legitimate
	// characters — matching captaincore_site_environment_update_func.
	$fields = [];
	foreach ( [ 'environment', 'address', 'home_directory', 'home_url', 'username', 'database_username', 'protocol', 'port', 'provider', 'start' ] as $field ) {
		$fields[ $field ] = sanitize_text_field( (string) $request->get_param( $field ) );
	}
	if ( $request->get_param( 'updates_enabled' ) !== null ) {
		$fields['updates_enabled'] = $request->get_param( 'updates_enabled' );
	}
	foreach ( [ 'password', 'database_password' ] as $field ) {
		$fields[ $field ] = (string) $request->get_param( $field );
	}
	$result = ( new CaptainCore\Site( $site_id ) )->create_environment( $fields );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return $result + [ 'environments' => ( new CaptainCore\Site( $site_id ) )->environments() ];
}

/**
 * Link a staging environment that already exists at the hosting provider.
 * Distinct from POST /providers/{provider}/deploy-to-staging, which CREATES
 * one (and kicks a ProviderAction chain the browser has to poll).
 */
function captaincore_site_environment_connect_func( WP_REST_Request $request ) {
	$site_id = intval( $request['id'] );
	$current = ( new CaptainCore\Sites )->get( $site_id );
	if ( empty( $current ) ) {
		return new WP_Error( 'not_found', 'Site not found', [ 'status' => 404 ] );
	}
	$environment = sanitize_text_field( (string) $request->get_param( 'environment' ) );
	$result      = ( new CaptainCore\Site( $site_id ) )->connect_provider_environment( $environment ? $environment : 'Staging' );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( $result['status'] === 'connected' ) {
		$result['environments'] = ( new CaptainCore\Site( $site_id ) )->environments();
	}
	return $result;
}

function captaincore_site_environment_delete_func( WP_REST_Request $request ) {
	$site_id = intval( $request['id'] );
	$env_id  = intval( $request['environment_id'] );
	$site    = new CaptainCore\Site( $site_id );
	$current = ( new CaptainCore\Sites )->get( $site_id );
	if ( empty( $current ) || ! in_array( $env_id, $site->environment_ids() ) ) {
		return new WP_Error( 'not_found', 'Environment not found for this site', [ 'status' => 404 ] );
	}
	$environment = ( new CaptainCore\Environments )->get( $env_id );
	if ( empty( $environment ) || $environment->environment === 'Production' ) {
		return new WP_Error( 'protected', 'The Production environment can not be deleted', [ 'status' => 400 ] );
	}
	( new CaptainCore\Environments )->delete( $env_id );
	// The sites table carries a denormalized environments cache that the fleet
	// listing reads; without this the deleted environment kept showing there.
	CaptainCore\Sites::update_environments_cache( $site_id );
	CaptainCore\ActivityLog::log( 'deleted', 'site', $site_id, $current->name, "Deleted {$environment->environment} environment record for {$current->name}", [], $current->customer_id ? $current->customer_id : null );
	CaptainCore\Run::CLI( "site sync {$site_id}" );
	return [ 'response' => 'Successfully deleted environment' ];
}

function captaincore_sites_details_func( WP_REST_Request $request ) {
	$post_id     = intval( $request['id'] );
	if ( ! captaincore_verify_permissions( $post_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}
	$site        = new CaptainCore\Site( $post_id );
	$account     = $site->account();
	$domains     = $site->domains();
	$shared_with = $site->shared_with();
	$site        = $site->fetch();
	return [
		"site"        => $site,
		"account"     => $account,
		"domains"     => $domains,
		"shared_with" => $shared_with,
		"kinsta_access" => CaptainCore\KinstaAccess::available( $post_id ),
	];
}

function captaincore_sites_fetch_func( WP_REST_Request $request ) {
	$post_ids = $request->get_param( 'post_ids' );
	$post_id  = $request->get_param( 'post_id' );
	$sites    = [];
	if ( ! empty( $post_ids ) && is_array( $post_ids ) ) {
		foreach( $post_ids as $id ) {
			if ( ! captaincore_verify_permissions( intval( $id ) ) ) {
				continue;
			}
			$site    = new CaptainCore\Site( intval( $id ) );
			$sites[] = $site->fetch();
		}
	} elseif ( $post_id ) {
		$post_id = intval( $post_id );
		if ( ! captaincore_verify_permissions( $post_id ) ) {
			return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
		}
		$site    = new CaptainCore\Site( $post_id );
		$sites[] = $site->fetch();
	}
	return $sites;
}

function captaincore_listen_processes_func( WP_REST_Request $request ) {
	if ( ! ( new CaptainCore\User )->is_admin() ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}
	$command = "running listen";
	return CaptainCore\Run::task( $command );
}

function captaincore_sites_users_func( WP_REST_Request $request ) {
	$post_id = intval( $request['id'] );
	if ( ! captaincore_verify_permissions( $post_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}
	$args = [];
	if ( $request->get_param( 'per_page' ) !== null ) {
		$args = [
			'per_page' => $request->get_param( 'per_page' ),
			'page'     => $request->get_param( 'page' ) ?? 1,
			'search'   => (string) $request->get_param( 'search' ),
		];
	}
	return ( new CaptainCore\Site( $post_id ) )->users( $args );
}

function captaincore_dns_bulk_func( WP_REST_Request $request ) {
	global $wpdb;
	$domain_id      = intval( $request['id'] );
	$record_updates = $request->get_param( 'record_updates' );
	$responses      = [];

	// Look up CaptainCore domain by Constellix remote_id for activity logging
	$cc_domain         = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}captaincore_domains WHERE remote_id = %s", $domain_id ) );
	$cc_domain_id      = $cc_domain->domain_id ?? null;
	$cc_domain_name    = $cc_domain->name ?? null;
	$cc_account_ids    = $cc_domain_id ? array_column( ( new CaptainCore\AccountDomain() )->where( [ "domain_id" => $cc_domain_id ] ), "account_id" ) : [];
	$cc_account_id     = $cc_account_ids[0] ?? null;

	// Verify user has permission to modify this domain
	if ( $cc_domain_id ) {
		$verify = ( new CaptainCore\Domains )->verify( $cc_domain_id );
		if ( ! $verify ) {
			return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
		}
	} else {
		// Domain not found in CaptainCore — only admins can proceed
		if ( ! ( new CaptainCore\User )->is_admin() ) {
			return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
		}
	}

	foreach ( $record_updates as $record_update ) {

		// Interpolated into the Constellix API path - int only, or it can
		// steer the request at another tenant's zone.
		$record_id     = (int) ( $record_update['record_id'] ?? 0 );
		$record_type   = strtolower($record_update['record_type']);
		$record_name   = $record_update['record_name'];
		$record_value  = $record_update['record_value'];
		$record_ttl    = $record_update['record_ttl'];
		$record_status = $record_update['record_status'];

		if ( $record_status == 'new-record' ) {
			if ( $record_type == 'mx' ) {
				$mx_records = [];
				foreach ( $record_value as $mx_record ) {
					$mx_records[] = [
						'server'   => $mx_record['server'],
						'priority' => $mx_record['priority'],
						'enabled'  => true,
					];
				}
				$post = [
					'name'  => $record_name,
					'type'  => $record_type,
					'ttl'   => $record_ttl,
					'value' => $mx_records,
				];
			} elseif ( $record_type == 'txt' or $record_type == 'a' or $record_type == 'aname' or $record_type == 'cname' or $record_type == 'aaaa' or $record_type == 'spf' ) {
				$records = [];
				foreach ( $record_value as $record ) {
					$records[] = [
						'value'   => stripslashes( $record['value'] ),
						'enabled' => true,
					];
				}
				$post = [
					'type'  => $record_type,
					'name'  => "$record_name",
					'ttl'   => $record_ttl,
					'value' => $records,
				];
				$record_value = $records;
			} elseif ( $record_type == 'http' ) {
				$post = [
					'name'  => $record_name,
					'type'  => $record_type,
					'ttl'   => $record_ttl,
					'value' => [
						'hard'         => true,
						'url'          => $record_value,
						'redirectType' => '301',
					],
				];
				$record_value = [
					'hard'         => true,
					'url'          => $record_value,
					'redirectType' => '301',
				];
			} elseif ( $record_type == 'srv' ) {
				$srv_records = [];
				foreach ( $record_value as $srv_record ) {
					$srv_records[] = [
						'enabled'  => true,
						'host'     => $srv_record['host'],
						'priority' => $srv_record['priority'],
						'weight'   => $srv_record['weight'],
						'port'     => $srv_record['port'],
					];
				}
				$post = [
					'type'  => $record_type,
					'name'  => $record_name,
					'ttl'   => $record_ttl,
					'value' => $srv_records,
				];
			} else {
				$post = [
					'type'  => $record_type,
					'name'  => $record_name,
					'ttl'   => $record_ttl,
					'value' => $record_value,
				];
			}
			$response = CaptainCore\Remote\Constellix::post( "domains/$domain_id/records", $post );
			if ( ! empty( $response->errors->general ) ) {
				$response->errors = $response->errors->general;
			}
			if ( ! empty( $response->errors ) && is_object( $response->errors ) ) {
				$errors = "";
				foreach( $response->errors as $key => $value ){
					$value  = implode( " and ", $value );
					$errors = "{$errors}{$key}: {$value} ";
				}
				$response->errors = $errors;
			}
			$response->record_status = "new-record";
			$response->record_id     = $response->data->id ?? null;
			$response->record_name   = $record_name;
			$response->record_value  = $record_value;
			$response->type          = $record_type;
			if ( empty( $response->errors ) ) {
				CaptainCore\ActivityLog::log( 'created', 'dns_record', $cc_domain_id, $cc_domain_name, "Created {$record_type} record '{$record_name}' for {$cc_domain_name}", [ 'type' => $record_type, 'name' => $record_name ], $cc_account_id );
			}
			$responses[] = $response;
		}

		if ( $record_status == 'edit-record' ) {
			if ( $record_type == 'mx' ) {
				$mx_records = [];
				foreach ( $record_value as $mx_record ) {
					$mx_records[] = [
						'server'   => $mx_record['server'],
						'priority' => $mx_record['priority'],
						'enabled'  => true,
					];
				}
				$post = [
					'name'  => $record_name,
					'type'  => $record_type,
					'ttl'   => $record_ttl,
					'value' => $mx_records,
				];
			} elseif ( $record_type == 'txt' or $record_type == 'a' or $record_type == 'aname' or $record_type == 'cname' or $record_type == 'aaaa' or $record_type == 'spf' ) {
				$records = [];
				foreach ( $record_value as $record ) {
					$value = is_string( $record['value'] ) ? stripslashes( $record['value'] ) : $record['value'];
					if ( is_array( $record ) && ! empty( $record["value"] ) ) {
						$record['value'] = stripslashes($record['value']);
					}
					if ( is_array( $record ) && ! empty( $record["enabled"] ) ) {
						$record["enabled"] = true;
						$records[] = $record;
						continue;
					}
					if ( $record_type == 'txt' and $value[0] != '"' and $value[-1] != '"' ) {
						$value = "\"{$value}\"";
					}
					$records[] = $value;
				}
				$post = [
					'name'  => "$record_name",
					'type'  => $record_type,
					'ttl'   => $record_ttl,
					'value' => $records,
				];
			} elseif ( $record_type == 'http' ) {
				$post = [
					'name'  => $record_name,
					'type'  => $record_type,
					'ttl'   => $record_ttl,
					'value' => [
						'hard'         => true,
						'url'          => $record_value,
						'redirectType' => '301',
					],
				];
			} elseif ( $record_type == 'cname' ) {
				$post = array(
					'name' => $record_name,
					'host' => $record_value,
					'ttl'  => $record_ttl,
				);
			} elseif ( $record_type == 'srv' ) {
				$srv_records = [];
				foreach ( $record_value as $srv_record ) {
					$srv_records[] = [
						'host'     => $srv_record['host'],
						'priority' => $srv_record['priority'],
						'weight'   => $srv_record['weight'],
						'port'     => $srv_record['port'],
						'enabled'  => true,
					];
				}
				$post = [
					'type'  => $record_type,
					'name'  => $record_name,
					'ttl'   => $record_ttl,
					'value' => $srv_records,
				];
			} else {
				$post = [
					'type'  => $record_type,
					'name'  => $record_name,
					'ttl'   => $record_ttl,
					'value' => [
						[
							'value'   => stripslashes( $record_value ),
							'enabled' => true,
						],
					],
				];
			}
			$response                = CaptainCore\Remote\Constellix::put( "domains/$domain_id/records/$record_id", $post );
			$response->domain_id     = $domain_id;
			$response->record_id     = $record_id;
			$response->record_type   = $record_type;
			$response->record_status = $record_status;
			if ( empty( $response->errors ) ) {
				CaptainCore\ActivityLog::log( 'updated', 'dns_record', $cc_domain_id, $cc_domain_name, "Updated {$record_type} record '{$record_name}' for {$cc_domain_name}", [ 'type' => $record_type, 'name' => $record_name ], $cc_account_id );
			}
			$responses[]             = $response;
		}

		if ( $record_status == 'remove-record' ) {
			$response                = CaptainCore\Remote\Constellix::delete( "domains/$domain_id/records/$record_id" );
			$response->domain_id     = $domain_id;
			$response->record_id     = $record_id;
			$response->record_type   = $record_type;
			$response->record_status = $record_status;
			if ( empty( $response->errors ) ) {
				CaptainCore\ActivityLog::log( 'deleted', 'dns_record', $cc_domain_id, $cc_domain_name, "Deleted {$record_type} record '{$record_name}' for {$cc_domain_name}", [ 'type' => $record_type, 'name' => $record_name ], $cc_account_id );
			}
			$responses[]             = $response;
		}
	}

	return $responses;
}

function captaincore_fetch_plugins_func( WP_REST_Request $request ) {
	require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
	$arguments = array(
		'per_page' => 9,
		'page'     => $request->get_param( 'page' ),
		'browse'   => 'popular',
		'is_ssl'   => true,
	);
	$search = $request->get_param( 'value' );
	if ( $search ) {
		$arguments['search'] = $search;
		unset( $arguments['browse'] );
	}
	return plugins_api( 'query_plugins', $arguments );
}

function captaincore_fetch_themes_func( WP_REST_Request $request ) {
	require_once ABSPATH . 'wp-admin/includes/theme.php';
	$arguments = array(
		'per_page' => 9,
		'page'     => $request->get_param( 'page' ),
		'browse'   => 'popular',
		'is_ssl'   => true,
	);
	$search = $request->get_param( 'value' );
	if ( $search ) {
		$arguments['search'] = $search;
		unset( $arguments['browse'] );
	}
	return themes_api( 'query_themes', $arguments );
}

function captaincore_mailgun_events_func( WP_REST_Request $request ) {
	$post_id = intval( $request['id'] );
	if ( ! captaincore_verify_permissions( $post_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}
	$fetch    = (new CaptainCore\Site( $post_id ))->get();
	$mailgun  = $fetch->mailgun;
	$response             = (object) [];
	$response->items      = [];
	$response->pagination = [];
	$page = $request->get_param( 'page' );
	if ( $page ) {
		$domains = CaptainCore\Remote\Mailgun::page( $mailgun, $page );
	} else {
		$domains = CaptainCore\Remote\Mailgun::get( "v3/$mailgun/events", [ "event" => "accepted OR rejected OR delivered OR failed OR complained", 'limit' => 300 ] );
	}
	foreach ( $domains->items as $item ) {
		$description = $item->recipient;
		if ( $item->message->headers->from ) {
			$from        = $item->message->headers->from;
			$description = "{$from} -> {$description}";
		}
		$response->items[] = [
			"timestamp"   => $item->timestamp,
			"event"       => $item->event,
			"description" => $description,
			"message"     => $item->message,
		];
		$response->pagination["next"]     = $domains->paging->next;
	}
	return $response;
}

function captaincore_fetch_configs_func( WP_REST_Request $request ) {
	if ( ! ( new CaptainCore\User )->is_admin() ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}
	$command  = "configs fetch vars";
	$response = CaptainCore\Run::CLI( $command );
	// Store results in wp_options.captaincore_settings
	$captaincore_settings = json_decode( $response );
	unset($captaincore_settings->websites);
	update_option("captaincore_settings", $captaincore_settings );
	return $captaincore_settings;
}

function captaincore_create_site_account_func( WP_REST_Request $request ) {
	if ( ! ( new CaptainCore\User )->is_admin() ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}
	$name     = trim( $request->get_param( 'name' ) ?? '' );
	$time_now = date("Y-m-d H:i:s");
	$defaults = [
		"email"    => "",
		"timezone" => "",
		"recipes"  => [],
		"users"    => [],
	];
	$account_id = ( new CaptainCore\Accounts )->insert( [
		"name"       => $name,
		"status"     => "active",
		"created_at" => $time_now,
		"updated_at" => $time_now,
		"defaults"   => json_encode( $defaults ),
	] );
	( new CaptainCore\Account( $account_id, true ) )->calculate_totals();
	( new CaptainCore\Account( $account_id, true ) )->sync();
	return $account_id;
}

function captaincore_usage_breakdown_func( WP_REST_Request $request ) {
	$post_id = intval( $request['id'] );
	if ( ! captaincore_verify_permissions( $post_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}
	$site = ( new CaptainCore\Site( $post_id ) )->get();

	// Verifying the site is not the same as verifying its account - the two can
	// belong to different tenants - and the second argument here skips the check
	// the Account constructor would otherwise make.
	if ( empty( $site->account_id ) || ! ( new CaptainCore\User )->verify_accounts( [ $site->account_id ] ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}

	$account = new CaptainCore\Account( $site->account_id, true );
	return $account->usage_breakdown();
}

function captaincore_sites_update_logs_func( WP_REST_Request $request ) {
	$post_id = intval( $request['id'] );
	if ( ! captaincore_verify_permissions( $post_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}
	return ( new CaptainCore\Site( $post_id ))->update_logs();
}

function captaincore_check_verification_func( WP_REST_Request $request ) {
	$site_id   = intval( $request->get_param( 'site_id' ) );
	$domain_id = $request->get_param( 'domain_id' );
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}
	$kinsta  = new CaptainCore\Providers\Kinsta();
	$result  = $kinsta->check_verification( $site_id, $domain_id );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return $result;
}

function captaincore_provider_new_func( $request ) {
	$provider = $request->get_param( "provider" );
	return ( new CaptainCore\Provider )->create( $provider );
}

function captaincore_provider_update_func( $request ) {
	$provider_id = intval( $request['id'] );
	if ( ! ( new CaptainCore\Provider( $provider_id ) )->verify_ownership() ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	// Unsetting two columns left the rest of the row writable, including user_id
	// and provider - one decides who the record belongs to, the other decides
	// which adapter reads it. Whitelist what an update may actually change.
	$input  = (array) $request->get_param( "provider" );
	$update = [
		"credentials" => wp_json_encode( $input["credentials"] ?? [] ),
		"updated_at"  => date( "Y-m-d H:i:s" ),
	];
	if ( isset( $input["name"] ) ) {
		$update["name"] = sanitize_text_field( $input["name"] );
	}
	// The edit dialog offers the provider type, so it stays writable - but as a
	// slug, since it selects which adapter reads the row. user_id is not here on
	// purpose: it decides who owns the record.
	if ( ! empty( $input["provider"] ) && preg_match( '/^[a-z0-9_-]{1,32}$/i', (string) $input["provider"] ) ) {
		$update["provider"] = strtolower( $input["provider"] );
	}
	return ( new CaptainCore\Providers )->update( $update, [ "provider_id" => $provider_id ] );
}

function captaincore_provider_delete_func( $request ) {
	$provider_id = intval( $request['id'] );
	if ( ! ( new CaptainCore\Provider( $provider_id ) )->verify_ownership() ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	return ( new CaptainCore\Providers )->delete( $provider_id );
}

function captaincore_provider_func( $request ) {
	return ( new CaptainCore\Provider )->all();
}

function captaincore_provider_verify_func( $request ) {
	$provider_id = intval( $request['id'] );
	$provider    = new CaptainCore\Provider( $provider_id );
	if ( ! $provider->verify_ownership() ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	return $provider->verify();
}

function captaincore_provider_themes_func( $request ) {
	if ( ! ( new CaptainCore\User )->has_known_role() ){
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	$provider = "CaptainCore\Providers\\" . ucfirst( $request->get_param( "provider" ) ?? '' );
	if ( ! class_exists( $provider ) || ! method_exists( $provider, 'themes' ) ) {
		return new WP_Error( 'invalid_provider', 'Unsupported provider.', [ 'status' => 400 ] );
	}
	return $provider::themes();
}

function captaincore_provider_theme_download_func( $request ) {
	$theme_id = $request->get_param( "id" );
	if ( ! ( new CaptainCore\User )->has_known_role() ){
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	$provider = "CaptainCore\Providers\\" . ucfirst( $request->get_param( "provider" ) ?? '' );
	if ( ! class_exists( $provider ) || ! method_exists( $provider, 'download_theme' ) ) {
		return new WP_Error( 'invalid_provider', 'Unsupported provider.', [ 'status' => 400 ] );
	}
	return $provider::download_theme( $theme_id );
}

function captaincore_provider_plugin_download_func( $request ) {
	$plugin_id = $request->get_param( "id" );
	if ( ! ( new CaptainCore\User )->has_known_role() ){
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	$provider = "CaptainCore\Providers\\" . ucfirst( $request->get_param( "provider" ) ?? '' );
	if ( ! class_exists( $provider ) || ! method_exists( $provider, 'download_plugin' ) ) {
		return new WP_Error( 'invalid_provider', 'Unsupported provider.', [ 'status' => 400 ] );
	}
	return $provider::download_plugin( $plugin_id );
}

function captaincore_provider_plugins_func( $request ) {
	if ( ! ( new CaptainCore\User )->has_known_role() ){
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	$provider = "CaptainCore\Providers\\" . ucfirst( $request->get_param( "provider" ) ?? '' );
	if ( ! class_exists( $provider ) || ! method_exists( $provider, 'plugins' ) ) {
		return new WP_Error( 'invalid_provider', 'Unsupported provider.', [ 'status' => 400 ] );
	}
	return $provider::plugins();
}

function captaincore_provider_remote_sites_func( $request ) {
	$provider_id = intval( $request['id'] );
	$provider    = new CaptainCore\Provider( $provider_id );
	if ( ! $provider->verify_ownership() ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	return $provider->fetch_remote_sites();
}

function captaincore_provider_import_func( $request ) {
	$provider_id = intval( $request['id'] );
	$provider    = new CaptainCore\Provider( $provider_id );
	if ( ! $provider->verify_ownership() ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	// Owning the provider row is not the same as belonging to the account the
	// sites get written to - import_sites() sets account_id and customer_id on
	// every row it creates.
	$account_id = intval( $request['account_id'] );
	if ( ! ( new CaptainCore\User )->is_admin() && ! captaincore_verify_permissions_account( $account_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	$sites      = $request['sites'];
	return $provider->import_sites( $sites, $account_id );
}

function captaincore_provider_new_site_func( $request ) {
	$user     = (object) ( new CaptainCore\User )->fetch();
	$provider = $request->get_param( "provider" );
	$site     = (object) $request['site'];
	$errors   = [];
	if ( empty( $site->name ) ) {
		$errors[] = "Missing name";
	}
	if ( ! empty( $site->name ) && ( strlen( $site->name ) < 5 || strlen( $site->name ) > 32 ) ) {
		$errors[] = "Name must be between 5 and 32 characters in length";
	}
	if ( empty( $site->domain ) ) {
		$errors[] = "Missing domain";
	}
	if ( ! ( new CaptainCore\User )->is_admin() && ! captaincore_verify_permissions_account( $site->account_id ) ){ 
		$errors[] = "Permission denied";
	}
	if ( ! ( new CaptainCore\User )->is_admin() && ! empty( $site->provider_id ) && ( $site->provider_id != "1" ) ) {
		$provider_lookup = CaptainCore\Providers::get( $site->provider_id );
		if ( $provider_lookup->user_id != $user->user_id ) {
			$errors[] = "Permission denied";
		}
	}
	// clone_site_id names the environment the new site is copied from, and it
	// is not validated anywhere else in the tree. Resolve it to a CaptainCore
	// site the caller can already reach, so it cannot name another tenant's.
	if ( ! empty( $site->clone_site_id ) ) {
		// Multiple rows can share a provider_site_id (imports, removed
		// duplicates) — the caller is entitled to clone if ANY of them is a
		// site they can reach, not just whichever row happens to sort first.
		$clone_rows = CaptainCore\Sites::where( [ "provider_site_id" => $site->clone_site_id ] );
		$clone_ok   = false;
		$is_admin   = ( new CaptainCore\User )->is_admin();
		foreach ( $clone_rows as $clone_row ) {
			if ( $is_admin || captaincore_verify_permissions( $clone_row->site_id ) ) {
				$clone_ok = true;
				break;
			}
		}
		if ( ! $clone_ok ) {
			$errors[] = "Permission denied for the clone source";
		}
	}

	// shared_with names the accounts the finished site is shared into, so each
	// one has to be an account the caller can actually reach. run() reads it
	// back with array_column(..., "account_id"), which fatals on a non-array.
	$shared_with = [];
	if ( ! empty( $site->shared_with ) && is_array( $site->shared_with ) ) {
		$is_admin = ( new CaptainCore\User )->is_admin();
		foreach ( $site->shared_with as $shared ) {
			$shared     = (array) $shared;
			$shared_id  = isset( $shared['account_id'] ) ? $shared['account_id'] : null;
			if ( ! CaptainCore\DB::is_valid_id( $shared_id ) ) {
				continue;
			}
			if ( ! $is_admin && ! captaincore_verify_permissions_account( (int) $shared_id ) ) {
				$errors[] = "Permission denied for a shared account";
				break;
			}
			$shared_with[] = [ "account_id" => (int) $shared_id ];
		}
	}

	// customer_id names the account the finished site is BILLED to, and
	// Sites::__construct() treats it as an owning account id - so an unchecked
	// value here manufactures a site link into any account in the fleet, which
	// /sites/{id}/invite then legitimately honours (shared access is allowed to
	// invite into the linked customer account by design). Verify it exactly as
	// account_id and shared_with above are verified.
	if ( ! empty( $site->customer_id ) ) {
		if ( ! CaptainCore\DB::is_valid_id( $site->customer_id ) ) {
			$errors[] = "Invalid customer account";
		} elseif ( ! ( new CaptainCore\User )->is_admin() && ! captaincore_verify_permissions_account( (int) $site->customer_id ) ) {
			$errors[] = "Permission denied for the customer account";
		}
	}

	if ( ! empty( $errors ) ) {
		return [
			'errors' => $errors,
		];
	}

	// Notes for the team ride along to an email only; they are never part of
	// the persisted provider action below.
	$notes = isset( $site->notes ) && is_string( $site->notes ) ? trim( wp_unslash( $site->notes ) ) : '';
	if ( function_exists( 'mb_substr' ) ) {
		$notes = mb_substr( $notes, 0, 2000 );
	} else {
		$notes = substr( $notes, 0, 2000 );
	}
	$clone_name = '';
	if ( ! empty( $site->clone_site_id ) && ! empty( $clone_rows ) ) {
		$clone_name = $clone_rows[0]->name ?? '';
	}

	// Rebuild the payload from the fields the dialog actually sends. The whole
	// object is persisted as ProviderActions.action and then read back by
	// ProviderAction::run() as its own state - result, step, site_id and
	// live_environment_id included - so anything extra that survives this point
	// is server state the caller got to choose.
	$site = (object) [
		"name"          => $site->name,
		"domain"        => $site->domain,
		"datacenter"    => empty( $site->datacenter ) ? "" : $site->datacenter,
		"clone_site_id" => empty( $site->clone_site_id ) || ( $site->start ?? '' ) === 'empty' ? "" : $site->clone_site_id,
		// empty: Kinsta's plain site, no WordPress (Kinsta::create_site_request).
		"start"         => ( $site->start ?? '' ) === 'empty' ? "empty" : "",
		"provider_id"   => empty( $site->provider_id ) ? "" : $site->provider_id,
		"account_id"    => empty( $site->account_id ) ? "" : $site->account_id,
		"customer_id"   => empty( $site->customer_id ) ? "" : (int) $site->customer_id,
		"shared_with"   => $shared_with,
	];

	$result = ( new CaptainCore\Provider( $provider ) )->new_site( $site );

	// Only a create the provider accepted gets the email, so the team never
	// chases notes for a site that does not exist.
	$accepted = is_array( $result ) && ! empty( $result['operation_id'] );
	if ( $notes !== '' && $accepted ) {
		$account_id = ! empty( $site->customer_id ) ? $site->customer_id : ( $result['customer_id'] ?? $site->account_id );
		$account    = $account_id ? ( new CaptainCore\Accounts )->get( $account_id ) : null;
		CaptainCore\Mailer::send_new_site_notes(
			[ 'name' => $site->name, 'domain' => $site->domain, 'datacenter' => $site->datacenter, 'clone' => $clone_name, 'start' => $site->start ],
			$notes,
			$account->name ?? '',
			$user
		);
	}

	return $result;
}

function captaincore_provider_deploy_to_staging_func( $request ) {
	$site_id = $request['site_id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	$provider = $request->get_param( "provider" );
	CaptainCore\ProcessLog::insert( "Deploy production to staging", $site_id );
	return ( new CaptainCore\Provider( $provider ) )->deploy_to_staging( $site_id );
}

function captaincore_provider_deploy_to_production_func( $request ) {
	$site_id = $request['site_id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	$provider = $request->get_param( "provider" );
	CaptainCore\ProcessLog::insert( "Deploy staging to production", $site_id );
	return ( new CaptainCore\Provider( $provider ) )->deploy_to_production( $site_id );
}

function captaincore_provider_swap_environments_func( $request ) {
	$site_id = $request['site_id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	$provider = $request->get_param( "provider" );
	CaptainCore\ProcessLog::insert( "Swap staging and production", $site_id );
	return ( new CaptainCore\Provider( $provider ) )->swap_environments( $site_id );
}

function captaincore_provider_actions_check_func( $request ) {
	if ( ! ( new CaptainCore\User )->has_known_role() ){
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	return ( new CaptainCore\ProviderAction )->check();
}

function captaincore_provider_actions_run_func( $request ) {
	if ( ! ( new CaptainCore\User )->has_known_role() ){
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	return ( new CaptainCore\ProviderAction( $request['id'] ) )->run();
}

// One action of the caller's own, finished or not, so the UI can show why a
// chain that left the active list failed.
function captaincore_provider_action_func( $request ) {
	if ( ! ( new CaptainCore\User )->has_known_role() ){
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	return ( new CaptainCore\ProviderAction( $request['id'] ) )->get();
}

function captaincore_provider_actions_func( $request ) {
	if ( ! ( new CaptainCore\User )->has_known_role() ){
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	return ( new CaptainCore\ProviderAction )->active();
}

/**
 * Generic REST callback to get domains for a site's environment.
 */
// Re-check a pending domain mapping and force-provision its verification
// records into the hosted DNS zone (bypasses the daily provisioning cache).
function captaincore_site_domain_verify_func( WP_REST_Request $request ) {
	$site_id   = $request['id'];
	$env_name  = $request['environment'];
	$domain_id = (string) $request->get_param( 'domain_id' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	if ( $domain_id === '' ) {
		return new WP_Error( 'missing_domain', 'domain_id is required.', [ 'status' => 400 ] );
	}

	$site = ( new CaptainCore\Sites )->get( $site_id );
	if ( ! $site || empty( $site->provider ) ) {
		return new WP_Error( 'no_provider', 'Site has no provider configured.', [ 'status' => 400 ] );
	}
	if ( empty( $site->provider_id ) ) {
		$provider = ( new \CaptainCore\Provider( $site->provider ) );
	} else {
		$provider = new \CaptainCore\Provider( $site->provider_id );
	}
	$response = $provider->verify_domain( $site_id, $env_name, $domain_id );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	return new WP_REST_Response( $response, 200 );
}

function captaincore_site_domains_get_func( WP_REST_Request $request ) {
    $site_id = $request['id'];
    $env_name = $request['environment'];

    if ( ! captaincore_verify_permissions( $site_id ) ) {
        return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
    }

    $site = ( new CaptainCore\Sites )->get( $site_id );
    if ( ! $site || empty( $site->provider ) ) {
        return new WP_Error( 'no_provider', 'Site has no provider configured.', [ 'status' => 400 ] );
    }

	if ( empty($site->provider_id) ) {
		$provider = ( new \CaptainCore\Provider( $site->provider ) );
	} else {
		$provider = new \CaptainCore\Provider( $site->provider_id );
	}
    $response = $provider->get_domains( $site_id, $env_name );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    return new WP_REST_Response( $response, 200 );
}

/**
 * Generic REST callback to add a domain to a site's environment.
 */
function captaincore_site_domain_add_func( WP_REST_Request $request ) {
    $site_id  = $request['id'];
    $env_name = $request['environment'];
    $params   = $request->get_json_params();

    if ( ! captaincore_verify_permissions( $site_id ) ) {
        return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
    }

    $site = ( new CaptainCore\Sites )->get( $site_id );
    if ( ! $site || empty( $site->provider ) ) {
        return new WP_Error( 'no_provider', 'Site has no provider configured.', [ 'status' => 400 ] );
    }

	if ( empty($site->provider_id) ) {
		$provider = ( new \CaptainCore\Provider( $site->provider ) );
	} else {
		$provider = new \CaptainCore\Provider( $site->provider_id );
	}
    $response = $provider->add_domain( $site_id, $env_name, $params );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    return new WP_REST_Response( $response, 202 );
}

/**
 * Generic REST callback to delete a domain from a site's environment.
 */
function captaincore_site_domain_delete_func( WP_REST_Request $request ) {
    $site_id  = $request['id'];
    $env_name = $request['environment'];
    $params   = $request->get_json_params();

    if ( ! captaincore_verify_permissions( $site_id ) ) {
        return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
    }

    $site = ( new CaptainCore\Sites )->get( $site_id );
    if ( ! $site || empty( $site->provider ) ) {
        return new WP_Error( 'no_provider', 'Site has no provider configured.', [ 'status' => 400 ] );
    }

	if ( empty($site->provider_id) ) {
		$provider = ( new \CaptainCore\Provider( $site->provider ) );
	} else {
		$provider = new \CaptainCore\Provider( $site->provider_id );
	}
    $response = $provider->delete_domain( $site_id, $env_name, $params );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    return new WP_REST_Response( $response, 202 );
}

/**
 * Generic REST callback to set the primary domain for a site's environment.
 */
function captaincore_site_domain_primary_func( WP_REST_Request $request ) {
    $site_id  = $request['id'];
    $env_name = $request['environment'];
    $params   = $request->get_json_params();

    if ( ! captaincore_verify_permissions( $site_id ) ) {
        return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
    }

    $site = ( new CaptainCore\Sites )->get( $site_id );
    if ( ! $site || empty( $site->provider ) ) {
        return new WP_Error( 'no_provider', 'Site has no provider configured.', [ 'status' => 400 ] );
    }

    $provider = new \CaptainCore\Provider( $site->provider_id );
    $response = $provider->set_primary_domain( $site_id, $env_name, $params );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    return new WP_REST_Response( $response, 202 );
}

function captaincore_schedule_script_func( $request ) {
	$environment_id = $request['environment_id'];
	$code           = $request['code'];

	// Verify the caller owns the site this environment belongs to before
	// scheduling code to run on it. Mirrors the update/delete handlers.
	$environment = CaptainCore\Environments::get( $environment_id );
	if ( empty( $environment ) || ! captaincore_verify_permissions( $environment->site_id ) ) {
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}

	$run_at         = (object) $request['run_at'];
	$timestamp      = new DateTime("$run_at->date $run_at->time", new DateTimeZone($run_at->timezone));
	$timestamp->setTimezone(new DateTimeZone('UTC'));
	$time_now       = date("Y-m-d H:i:s");
	$details 		= [
		"run_at" => $timestamp->getTimestamp()
	];
	$new_script = CaptainCore\Scripts::insert( [
		"environment_id" => $environment_id,
		"user_id"        => get_current_user_id(),
		"code"           => $code,
		"details"        => json_encode( $details ),
		"status"		 => "scheduled",
		"created_at"     => $time_now,
		"updated_at"     => $time_now,
	] );
	return $new_script;
}

function captaincore_update_script_func( $request ) {
	$script_id = $request['id'];
	$script    = CaptainCore\Scripts::get( $script_id );
	$site_id   = CaptainCore\Environments::get( $script->environment_id )->site_id;
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	$details   = json_decode( $script->details );
	$run_at    = (object) $request['run_at'];
	$time_now  = date("Y-m-d H:i:s");
	$timestamp = new DateTime("$run_at->date $run_at->time", new DateTimeZone($run_at->timezone));
	$timestamp->setTimezone(new DateTimeZone('UTC'));
	$details->run_at = $timestamp->getTimestamp();
	return ( new CaptainCore\Scripts )->update( [ "code" => $request['code'], 'details' => json_encode( $details ) ], [ "script_id" => $script_id ] );
}

function captaincore_delete_script_func( $request ) {
	$script_id = $request['id'];
	$script    = CaptainCore\Scripts::get( $script_id );
	$site_id   = CaptainCore\Environments::get( $script->environment_id )->site_id;
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	return ( new CaptainCore\Scripts )->delete( $script_id );
}

function captaincore_sites_func( $request ) {
	return ( new CaptainCore\Sites )->list();
}

function captaincore_site_update_func( $request ) {
	$site_id         = $request['id'];
	$updated_details = $request['details'];

	if ( ! is_numeric ( $site_id ) ) {
		$site = ( new CaptainCore\Sites )->where( [ "site" => $site_id ] );
		if ( count( $site ) == 1 ) {
			$site_id = $site[0]->site_id;
		}
	}

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}

	$site    = CaptainCore\Sites::get( $site_id );
	$details = empty( $site->details ) ? (object) [] : json_decode( $site->details );

	// Every key of the submitted object used to be copied onto the stored
	// details, so a caller could set fields this route was never meant to
	// expose - details.mailgun, for instance, is later interpolated into a
	// Mailgun API path, and its own route is administrator-gated. Both
	// interfaces send only the removal flag through here.
	$writable_details = [ 'removed' ];
	if ( ! ( new CaptainCore\User )->is_admin() ) {
		$updated_details = array_intersect_key(
			(array) $updated_details,
			array_flip( $writable_details )
		);
	}

	foreach ( $updated_details as $field => $value ) {
		$details->$field = $value;
		
		if ( $field == "removed" ) {
			$user = (object) ( new CaptainCore\User )->fetch();
			// $value is boolean: true (remove) or false (cancel removal)
			\CaptainCore\Mailer::send_site_removal_request( $site, $user, $value );
			$action      = $value ? 'requested_removal' : 'cancelled_removal';
			$description = $value ? "Requested removal of {$site->name}" : "Cancelled removal request for {$site->name}";
			CaptainCore\ActivityLog::log( $action, 'site', $site_id, $site->name, $description, [], $site->customer_id ?? null );
		}
	}

	CaptainCore\Sites::update(["details" => json_encode( $details ) ], [ "site_id" => $site_id ]);
	// Always answer with JSON. A bare `return;` serialises to an EMPTY body on
	// this WordPress build, which the SPA's fetch().json() rejects, so every
	// removal request showed "Could not update" even though the flag saved.
	return [ 'success' => true, 'site_id' => (int) $site_id, 'removed' => ! empty( $details->removed ) ];
}
function captaincore_site_delete_func( $request ) {
	$site_id = $request['id'];

	// Hard delete is ADMIN ONLY. verify_permissions() alone just proves the
	// caller owns the site, which would let any customer destroy their own
	// site (this dispatches the CLI `site delete`). Customers request removal
	// instead — POST /sites/{id} { details: { removed: true } } — which queues
	// it for an operator after the final backup.
	if ( ! ( new CaptainCore\User )->is_admin() ) {
		return new WP_Error( 'permission_denied', 'Only administrators can delete a site. Request removal instead.', [ 'status' => 403 ] );
	}

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}

	$site = new CaptainCore\Site( $site_id );
	$site_data = $site->get();
	$name = $site_data->name;
	// The get() bundle above omits provider_site_id and customer_id; read the raw row.
	$site_row = CaptainCore\Sites::get( $site_id );

	// Nothing below touches the host. `site delete` on the CLI drops the local
	// SQLite row and posts `site-delete` back, which removes the Manager row;
	// the Kinsta provider class has no site or environment delete at all. So
	// for a Kinsta site, first kick off a downloadable backup on every
	// environment (production + staging) so a final full snapshot is waiting
	// at Kinsta when an operator removes the site in MyKinsta. A backup that
	// Kinsta refuses does not block the delete; it is reported instead.
	$backup_note = '';
	if ( ( $site_row->provider ?? '' ) === 'kinsta' && ! empty( $site_row->provider_site_id ) ) {
		$backups = CaptainCore\Providers\Kinsta::request_final_backups( $site_id );
		$ok      = [];
		$failed  = [];
		foreach ( $backups as $backup ) {
			if ( $backup['ok'] ) {
				$ok[] = $backup['environment'];
			} else {
				$failed[] = trim( $backup['environment'] . ': ' . $backup['message'], ': ' );
			}
		}
		if ( ! empty( $ok ) ) {
			$backup_note .= ' Final Kinsta backup requested for ' . implode( ' and ', $ok ) . '.';
		}
		if ( ! empty( $failed ) ) {
			$backup_note .= ' Kinsta backup not requested (' . implode( '; ', $failed ) . ').';
		}
		CaptainCore\ActivityLog::log( 'final_backup_requested', 'site', $site_id, $name, 'Requested final Kinsta backups for ' . $name . ' before delete.' . $backup_note, [ 'backups' => $backups ], $site_row->customer_id ?? null );
	}

	captaincore_run_background_command( "site delete {$site_data->site}" );

	// Remove from CaptainCore Manager Database
	$site->mark_inactive();

	return [ 
		"site_id" => $site_id,
		"message" => "Site $name deleted." . $backup_note
	];
}

function captaincore_site_func( $request ) {

	$site_id     = $request['site'];
	$extras      = empty( $request['extras'] ) ? [] : $request['extras'];
	$environment = "production";

	if( strpos( $request['site'], "-" ) !== false ) {
		$split       = explode( "-", $site_id );
		$site_id     = $split[0];
		$environment = $split[1];
	}

	if( strpos( $request['site'], "@" ) !== false ) {
		$split       = explode( "@", $site_id );
		$site_id     = $split[0];
		$provider    = $split[1];
	}

	if( strpos( $environment, "@" ) !== false ) {
		$split       = explode( "@", $environment );
		$environment = $split[0];
		$provider    = $split[1];
	}

	$format  = empty( $request->get_param( "format" ) ) ? "json" : $request->get_param( "format" );
	$field   = empty( $request->get_param( "field" ) ) ? "" : $request->get_param( "field" );

	if ( ! is_numeric ( $site_id ) ) {
		$site = ( new CaptainCore\Sites )->where( [ "site" => $site_id ] );
		if ( count( $site ) == 1 ) {
			$site_id = $site[0]->site_id;
		}
	}

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}

	$site = ( new CaptainCore\Site( $site_id, $environment ) )->get( $format, $field, $extras );

	if ( ! empty( $field ) ) {
		if ( empty ( $site->{$field} ) ) {
			return;
		}
		return [ 
			"format" => "field",
			"data"   => $site->{$field}
		];
	}

	return $site;

}

function captaincore_me_update_pins_func( WP_REST_Request $request ) {
    $pins = $request->get_json_params();
    $user_id = get_current_user_id();
    
    // Basic validation
    if ( ! is_array( $pins ) ) {
        return new WP_Error( 'invalid_data', 'Pins must be an array.', [ 'status' => 400 ] );
    }

    update_user_meta( $user_id, 'captaincore_pinned_environments', $pins );

    return new WP_REST_Response( [ 'success' => true, 'pins' => $pins ], 200 );
}

/**
 * Generalized REST API for bulk site operations.
 */
function captaincore_bulk_tools_func( WP_REST_Request $request ) {
    $params       = $request->get_json_params();
    $tool         = isset( $params['tool'] ) ? $params['tool'] : '';
    $environments = isset( $params['environments'] ) ? $params['environments'] : [];
    $extra_params = isset( $params['params'] ) ? $params['params'] : [];
    $targets      = [];
    $site_ids     = [];

    if ( empty( $tool ) || empty( $environments ) ) {
        return new WP_Error( 'missing_data', 'Tool and at least one environment are required', [ 'status' => 400 ] );
    }

    foreach ( $environments as $environment_id ) {
        $env_obj = CaptainCore\Environments::get( $environment_id );
        if ( $env_obj ) {
            $site_obj = CaptainCore\Sites::get( $env_obj->site_id );
            // Security: Check individual site permissions
            if ( captaincore_verify_permissions( $site_obj->site_id ) ) {
                $targets[]  = "{$site_obj->site}-" . strtolower( $env_obj->environment );
                $site_ids[] = (int) $site_obj->site_id;
            }
        }
    }

    if ( empty( $targets ) ) {
        return new WP_Error( 'invalid_targets', 'No valid targets found or permission denied.', [ 'status' => 403 ] );
    }

    // Site identifiers as discrete argv elements (new array protocol — values
    // pass raw, the server execs them without a shell so nothing is re-parsed).
    $target_list = array_values( array_unique( $targets ) );

    // Map the tool name to the CLI argv
    switch ( $tool ) {
        case 'sync-data':
            $args = array_merge( [ 'sync-data' ], $target_list );
            break;
        case 'update':
            // Managed update (quicksave before/after + update log), same CLI
            // command v1's manual site update ran.
            $args = array_merge( [ 'update' ], $target_list );
            break;
        case 'deploy-defaults':
            $args = array_merge( [ 'site', 'deploy-defaults' ], $target_list );
            // Provider-side defaults the CLI cannot reach: MyKinsta access.
            if ( ( new CaptainCore\User )->is_admin() ) {
                foreach ( array_unique( $site_ids ) as $share_site_id ) {
                    CaptainCore\Providers\Kinsta::share_site_access( $share_site_id );
                }
            }
            break;
        case 'activate':
            $args = array_merge( [ 'activate' ], $target_list );
            break;
        case 'deactivate':
            $args = array_merge( [ 'deactivate' ], $target_list, [
                '--name=' . ( $extra_params['business_name'] ?? '' ),
                '--link=' . ( $extra_params['business_link'] ?? '' ),
            ] );
            break;
        case 'apply-https':
            $script = ( ! empty( $extra_params['www'] ) ) ? 'apply-https-with-www' : 'apply-https';
            $args   = array_merge( [ 'ssh' ], $target_list, [ '--script=' . $script ] );
            break;
		case 'launch':
			$domain_raw = $extra_params['domain'] ?? '';
			$domain = preg_replace( '#^https?://#', '', $domain_raw );
			$domain = rtrim( $domain, '/' );
			if ( ! preg_match( '/^[a-z0-9\-\.]+$/i', $domain ) ) {
				return new WP_Error( 'invalid_domain', 'Invalid domain name format.', [ 'status' => 400 ] );
			}
			$args = array_merge( [ 'ssh' ], $target_list, [ '--script=launch', '--', '--domain=' . $domain ] );
			break;
        case 'scan-errors':
            $args = array_merge( [ 'scan-errors' ], $target_list );
            break;
        case 'backup':
            $args = array_merge( [ 'backup', 'generate' ], $target_list );
            break;
        case 'snapshot':
            $args = array_merge( [ 'snapshot', 'generate' ], $target_list );
            break;
        default:
            return new WP_Error( 'invalid_tool', 'The requested tool is not supported.', [ 'status' => 400 ] );
    }

    if ( captaincore_is_api_request( $request ) ) {
        $async = ! empty( $request->get_json_params()['async'] );
        if ( $async ) {
            return CaptainCore\Run::background_task( $args );
        }
        return CaptainCore\Run::execute( $args );
    }

    return CaptainCore\Run::task( $args );
}

function captaincore_run_code_func( WP_REST_Request $request ) {
    $params       = $request->get_json_params();
    $code         = isset( $params['code'] ) ? $params['code'] : '';
    $environments = isset( $params['environments'] ) ? $params['environments'] : [];
    $targets      = [];

    // Run a stored recipe by id. Recipes::list() strips public system recipe
    // content for non-admins, so the client can't (and must not) send the
    // code — the stored content is resolved here after an access check:
    // public, own, or admin.
    $recipe_id = isset( $params['recipe_id'] ) ? intval( $params['recipe_id'] ) : 0;
    if ( $recipe_id && empty( $code ) ) {
        $recipe = CaptainCore\Recipes::get( $recipe_id );
        if ( ! captaincore_verify_recipe_permissions( [ $recipe_id ] ) ) {
            return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
        }
        $code = (string) $recipe->content;
    }

    if ( empty( $code ) ) {
        return new WP_Error( 'missing_code', 'Code is required', [ 'status' => 400 ] );
    }

    if ( empty( $environments ) ) {
        return new WP_Error( 'missing_environments', 'At least one environment is required', [ 'status' => 400 ] );
    }

    foreach ( $environments as $env_data ) {
        $environment_id = null;
        $site_obj       = null;
        $env_name       = null;

        // 1. Handle simple integer ID (e.g. [3365, 3358])
        if ( is_numeric( $env_data ) ) {
            $environment_id = $env_data;
        } 
        // 2. Handle Object/Array structure
        elseif ( is_array( $env_data ) || is_object( $env_data ) ) {
            $env_data = (object) $env_data;
            
            if ( ! empty( $env_data->environment_id ) ) {
                $environment_id = $env_data->environment_id;
            } elseif ( ! empty( $env_data->enviroment_id ) ) { // Handle common frontend typo
                $environment_id = $env_data->enviroment_id;
            } elseif ( ! empty( $env_data->site_id ) && ! empty( $env_data->environment ) ) {
                // Fallback: direct site_id + environment name. Resolve the name
                // against the site's own environments and carry the stored value
                // forward, so only a real environment can reach the CLI target.
                if ( captaincore_verify_permissions( $env_data->site_id ) ) {
                    $environment_id = ( new CaptainCore\Site( $env_data->site_id ) )->fetch_environment_id( $env_data->environment );
                    if ( ! empty( $environment_id ) ) {
                        $env_row  = ( new CaptainCore\Environments )->get( $environment_id );
                        $site_obj = CaptainCore\Sites::get( $env_data->site_id );
                        $env_name = strtolower( $env_row->environment );
                    }
                }
            }
        }

        // If we found an Environment ID, look up the details from the DB
        if ( $environment_id ) {
            $env_obj = CaptainCore\Environments::get( $environment_id );
            if ( $env_obj ) {
                $site_obj = CaptainCore\Sites::get( $env_obj->site_id );
                $env_name = strtolower( $env_obj->environment );
                
                // Security Check
                if ( ! captaincore_verify_permissions( $site_obj->site_id ) ) {
                    continue; 
                }
            }
        }

        // Construct the target string (e.g., "my-site-production")
        if ( $site_obj && $env_name ) {
            $targets[] = "{$site_obj->site}-{$env_name}";
        }
    }

    if ( empty( $targets ) ) {
        return new WP_Error( 'invalid_targets', 'No valid targets found or permission denied.', [ 'status' => 403 ] );
    }

    // Dedup targets and format command. The argv-array form is used so each
    // target stays a discrete argument - a string command is re-tokenized by
    // the CLI server, where a target carrying whitespace would become two.
    // Do not call stripslashes_deep(): $code arrives from decoded JSON or the
    // recipes table unslashed, so stripslashes destroys regexes and escapes.
    $targets      = array_values( array_unique( $targets ) );
    $encoded_code = base64_encode( (string) $code );

    // Dispatch to CLI. Large scripts travel in the structured payload field
    // (written to a temp file on the CLI server) so they never hit Linux's
    // 128 KB single-argument execve limit (MAX_ARG_STRLEN).
    if ( strlen( $encoded_code ) > 65536 ) {
        $command = array_merge( [ 'run' ], $targets );
        $payload = $encoded_code;
    } else {
        $command = array_merge( [ 'run' ], $targets, [ '--code=' . $encoded_code ] );
        $payload = '';
    }

    if ( captaincore_is_api_request( $request ) ) {
        $async = ! empty( $request->get_json_params()['async'] );
        if ( $async ) {
            return CaptainCore\Run::background_task( $command, $payload );
        }
        return CaptainCore\Run::execute( $command, $payload );
    }

    return CaptainCore\Run::task( $command, $payload );
}

function captaincore_site_analytics_func( $request ) {
	$site_id = $request['id'];

	// Verify the caller owns this site before returning its analytics.
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}

	$before      = strtotime( $request['from_at'] ?? '' );
	$after       = strtotime( $request['to_at'] ?? '' );
	$grouping    = strtolower( $request['grouping'] ?? '' );
	$environment = ! empty( $request['environment'] ) ? $request['environment'] : 'production';
	$fathom_id   = $request['fathom_id'];
	return ( new CaptainCore\Site( $site_id ) )->stats( $environment, $before, $after, $grouping, $fathom_id );
}

function captaincore_domain_check_func( $request ) {
	return $request['domain'];
	return new WP_REST_Response(null, 200);
	return new WP_REST_Response(null, 403);
	$authorized_domains = ( new CaptainCore\Domains )->authorized_domains();
	if ( in_array( $request['domain'], $authorized_domains ) ) {
		return "Domain Authorized";
	}
	return new WP_REST_Response(null, 503);
}

function captaincore_domain_func( $request ) {
	$domain_id = $request['id'];
	$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
	if ( ! $verify ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
	return ( new CaptainCore\Domain( $domain_id ) )->fetch();
}

function captaincore_domain_privacy_func( $request ) {
	$domain_id = $request['id'];
	$status    = $request['status'];
	$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
	if ( ! $verify ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
	if ( $status == "on" ) {
		return ( new CaptainCore\Domain( $domain_id ) )->privacy_on();
	}
	if ( $status == "off" ) {
		return ( new CaptainCore\Domain( $domain_id ) )->privacy_off();
	}
	return new WP_Error( 'request_invalid', 'Invalid Request', [ 'status' => 404 ] );
}

function captaincore_domain_lock_func( $request ) {
	$domain_id = $request['id'];
	$status    = $request['status'];
	$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
	if ( ! $verify ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
	if ( $status == "on" ) {
		return ( new CaptainCore\Domain( $domain_id ) )->lock();
	}
	if ( $status == "off" ) {
		return ( new CaptainCore\Domain( $domain_id ) )->unlock();
	}
	return new WP_Error( 'request_invalid', 'Invalid Request', [ 'status' => 404 ] );
}

function captaincore_domain_update_contacts_func( $request ) {
	$domain_id = $request['id'];
	$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
	if ( ! $verify ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
    return ( new CaptainCore\Domain( $domain_id ) )->set_contacts( $request['contacts'] );
}

function captaincore_domain_update_nameservers_func( $request ) {
	$domain_id = $request['id'];
	$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
	if ( ! $verify ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
    return ( new CaptainCore\Domain( $domain_id ) )->set_nameservers( $request['nameservers'] );
}

function captaincore_domain_auth_code_func( $request ) {
	$domain_id = $request['id'];
	$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
	if ( ! $verify ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
	$domain    = ( new CaptainCore\Domains )->get( $domain_id );

	if ( empty( $domain->provider_id ) ) {
		return new WP_Error( 'no_domain', 'No records', [ 'status' => 200 ] );
	}

	return ( new CaptainCore\Domain( $domain_id ) )->auth_code();
}

/**
 * REST API callback to update a domain's account link based on a site.
 * Verifies user has permission for both the domain and the site.
 *
 * @param WP_REST_Request $request The request object.
 * @return WP_REST_Response|WP_Error The response object.
 */
function captaincore_domain_update_site_link_func( WP_REST_Request $request ) {
    $domain_id = $request['id'];
    $site_id   = $request->get_param('site_id');

    if ( empty($site_id) ) {
        return new WP_Error( 'missing_param', 'Site ID is required.', [ 'status' => 400 ] );
    }

    // Verify permissions for both domain and site
    if ( ! ( new \CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'permission_denied_domain', 'Permission denied for this domain.', [ 'status' => 403 ] );
    }
    if ( ! ( new \CaptainCore\Sites )->verify( $site_id ) ) {
        return new WP_Error( 'permission_denied_site', 'Permission denied for the selected site.', [ 'status' => 403 ] );
    }

    // Get the site to find its customer account
    $site = \CaptainCore\Sites::get( $site_id );
    if ( ! $site || empty( $site->customer_id ) || $site->customer_id == "0" ) {
        return new WP_Error( 'no_customer_account', 'The selected site does not have a valid customer account linked.', [ 'status' => 400 ] );
    }

    $account_id_to_link = $site->customer_id;

    // The domain and the site were both verified, but the account the domain is
    // being moved to is a third object taken from the site row - and a relink
    // carries DNS record control and the registrar transfer code with it.
    if ( ! ( new \CaptainCore\User )->verify_accounts( [ $account_id_to_link ] ) ) {
        return new WP_Error( 'permission_denied', 'You do not have access to the destination account.', [ 'status' => 403 ] );
    }

    // Use the existing assign_accounts method to link the domain to this single account
    // This will overwrite any existing links, which matches the client-side's expectation.
    ( new \CaptainCore\Domain( $domain_id ) )->assign_accounts( [ $account_id_to_link ] );

    return new WP_REST_Response( [ 'message' => 'Domain billing account updated successfully.' ], 200 );
}

/**
 * A WP_Error for a failed Constellix call, with a message the panel can show
 * as is: 503 for an outage on their side, 400 when they rejected the request.
 *
 * @param mixed  $response A failure from CaptainCore\Remote\Constellix.
 * @param string $action   What was attempted, e.g. "save the DNS record".
 */
function captaincore_constellix_rest_error( $response, $action ) {
	$status = CaptainCore\Remote\Constellix::rest_status( $response );
	return new WP_Error(
		$status === 503 ? 'constellix_unavailable' : 'constellix_error',
		CaptainCore\Remote\Constellix::user_message( $response, $action ),
		[ 'status' => $status, 'details' => is_object( $response ) ? ( $response->errors ?? [] ) : [] ]
	);
}

function captaincore_dns_func( $request ) {
	$domain_id = $request['id'];
	$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
	if ( ! $verify ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
	$remote_id = ( new CaptainCore\Domains )->get( $domain_id )->remote_id;

	if ( empty( $remote_id ) ) {
		return new WP_Error( 'no_zone', 'No DNS zone found for this domain.', [ 'status' => 404 ] );
	}

	$domain  = CaptainCore\Remote\Constellix::get( "domains/$remote_id" );
	// Query args go through the parameters array — the wrapper's
	// endpoint_is_safe() guard rejects any endpoint containing "?".
	$records = CaptainCore\Remote\Constellix::get( "domains/$remote_id/records", [ "perPage" => 100 ] );

	// An outage must not read as an empty zone: before this check caught
	// 5xx replies the DNS tab showed "no records" while the zone was live.
	foreach ( [ $records, $domain ] as $response ) {
		if ( CaptainCore\Remote\Constellix::is_error( $response ) ) {
			return captaincore_constellix_rest_error( $response, 'load DNS records' );
		}
	}

	// Handle pagination if there are more records. A failed later page is an
	// error too: a partial list would offer the missing records as absent.
	if ( ! empty( $records->meta->pagination->total ) ) {
		$steps = ceil( $records->meta->pagination->total / 100 );
		for ($i = 1; $i < $steps; $i++) {
			$page = $i + 1;
			$additional_records = CaptainCore\Remote\Constellix::get( "domains/$remote_id/records", [ "page" => $page, "perPage" => 100 ] );
			if ( CaptainCore\Remote\Constellix::is_error( $additional_records ) ) {
				return captaincore_constellix_rest_error( $additional_records, 'load DNS records' );
			}
			if ( ! empty( $additional_records->data ) ) {
				$records->data = array_merge($records->data, $additional_records->data);
			}
		}
	}

	// Sort records if data exists
	if ( ! empty( $records->data ) && is_array( $records->data ) ) {
		array_multisort( array_column( $records->data, 'type' ), SORT_ASC, array_column( $records->data, 'name' ), SORT_ASC, $records->data );
	}

	return [ 
		"records"     => $records->data ?? [], 
		"nameservers" => $domain->data->nameservers ?? [] 
	];
}

/**
 * Formats DNS record data for the Constellix API.
 *
 * @param string $record_type   The type of the DNS record (A, AAAA, CNAME, etc.).
 * @param string $record_name   The name of the DNS record.
 * @param mixed  $record_value  The value of the DNS record.
 * @param int    $record_ttl    The TTL for the DNS record.
 * @return array The formatted post data for the API request.
 */
function captaincore_format_dns_record_for_api( $record_type, $record_name, $record_value, $record_ttl ) {
    $record_type = strtolower( $record_type );
    $post_data   = [
        'name' => $record_name,
        'type' => $record_type,
        'ttl'  => $record_ttl,
    ];

    if ( in_array( $record_type, [ 'a', 'aaaa', 'aname', 'cname', 'txt', 'spf' ] ) ) {
        $records = [];
        foreach ( (array) $record_value as $record ) {
            $records[] = [
                'value'   => stripslashes( $record['value'] ),
                'enabled' => true,
            ];
        }
        $post_data['value'] = $records;
    } elseif ( $record_type == 'mx' ) {
        $mx_records = [];
        foreach ( (array) $record_value as $mx_record ) {
            $mx_records[] = [
                'server'   => $mx_record['server'],
                'priority' => $mx_record['priority'],
                'enabled'  => true,
            ];
        }
        $post_data['value'] = $mx_records;
    } elseif ( $record_type == 'srv' ) {
        $srv_records = [];
        foreach ( (array) $record_value as $srv_record ) {
            $srv_records[] = [
                'host'     => $srv_record['host'],
                'priority' => $srv_record['priority'],
                'weight'   => $srv_record['weight'],
                'port'     => $srv_record['port'],
                'enabled'  => true,
            ];
        }
        $post_data['value'] = $srv_records;
    } elseif ( $record_type == 'http' ) {
        $post_data['value'] = [
            'hard'         => true,
            'url'          => $record_value,
            'redirectType' => '301',
        ];
    } else {
        $post_data['value'] = $record_value;
    }

    return $post_data;
}

/**
 * REST API callback to create a DNS record.
 *
 * @param WP_REST_Request $request The request object.
 * @return WP_REST_Response|WP_Error The response object.
 */
function captaincore_create_dns_record( WP_REST_Request $request ) {
    $domain_id    = $request['id'];
	$remote_id    = ( new CaptainCore\Domains )->get( $domain_id )->remote_id;
    $record_type  = $request->get_param( 'type' );
    $record_name  = $request->get_param( 'name' );
    $record_value = $request->get_param( 'value' );
    $record_ttl   = $request->get_param( 'ttl' );

    $post_data = captaincore_format_dns_record_for_api( $record_type, $record_name, $record_value, $record_ttl );
    $response  = CaptainCore\Remote\Constellix::post( "domains/$remote_id/records", $post_data );

    if ( CaptainCore\Remote\Constellix::is_error( $response ) ) {
        return captaincore_constellix_rest_error( $response, 'add the DNS record' );
    }

    return new WP_REST_Response( $response, 201 );
}

/**
 * REST API callback to update a DNS record.
 *
 * @param WP_REST_Request $request The request object.
 * @return WP_REST_Response|WP_Error The response object.
 */
function captaincore_update_dns_record( WP_REST_Request $request ) {
    $domain_id    = $request['id'];
	$remote_id    = ( new CaptainCore\Domains )->get( $domain_id )->remote_id;
    $record_id    = (int) $request['record_id'];
    $record_type  = $request->get_param( 'type' );
    $record_name  = $request->get_param( 'name' );
    $record_value = $request->get_param( 'value' );
    $record_ttl   = $request->get_param( 'ttl' );

    $post_data = captaincore_format_dns_record_for_api( $record_type, $record_name, $record_value, $record_ttl );
    $response  = CaptainCore\Remote\Constellix::put( "domains/$remote_id/records/$record_id", $post_data );

    if ( CaptainCore\Remote\Constellix::is_error( $response ) ) {
        return captaincore_constellix_rest_error( $response, 'save the DNS record' );
    }

    return new WP_REST_Response( $response, 200 );
}

/**
 * REST API callback to delete a DNS record.
 *
 * @param WP_REST_Request $request The request object.
 * @return WP_REST_Response|WP_Error The response object.
 */
function captaincore_delete_dns_record( WP_REST_Request $request ) {
    $domain_id = $request['id'];
	$remote_id    = ( new CaptainCore\Domains )->get( $domain_id )->remote_id;
    $record_id = (int) $request['record_id'];

    $response = CaptainCore\Remote\Constellix::delete( "domains/$remote_id/records/$record_id" );

    if ( CaptainCore\Remote\Constellix::is_error( $response ) ) {
        return captaincore_constellix_rest_error( $response, 'delete the DNS record' );
    }

    return new WP_REST_Response( [ 'message' => 'Record deleted successfully.' ], 200 );
}

/**
 * The Route 53 replica row for a domain, or a WP_Error the editor can show.
 */
function captaincore_dns_route53_row( $domain_id ) {
	$domain = ( new CaptainCore\Domains )->get( (int) $domain_id );
	if ( empty( $domain->name ) ) {
		return new WP_Error( 'not_found', 'Domain not found.', [ 'status' => 404 ] );
	}
	if ( ! CaptainCore\Remote\Route53::configured() ) {
		return new WP_Error( 'route53_not_configured', CaptainCore\Remote\Route53::MISSING_KEYS, [ 'status' => 400 ] );
	}
	$row = CaptainCore\DnsReplicas::for_zone( $domain->name );
	if ( ! $row || $row->remote_zone_id === '' ) {
		return new WP_Error( 'no_replica', 'This zone has not been copied to Route 53 yet.', [ 'status' => 404 ] );
	}
	return $row;
}

function captaincore_dns_route53_func( WP_REST_Request $request ) {
	$row = captaincore_dns_route53_row( $request['id'] );
	if ( is_wp_error( $row ) ) {
		return $row;
	}
	$records = CaptainCore\DnsReplica::editor_records( $row );
	if ( is_wp_error( $records ) ) {
		return $records;
	}
	return [
		'records'        => $records,
		'nameservers'    => CaptainCore\DnsReplica::nameservers(),
		'provider'       => 'route53',
		'zone_id'        => $row->remote_zone_id,
		'status'         => $row->status,
		'last_synced_at' => $row->last_synced_at,
		'skipped'        => json_decode( (string) $row->skipped, true ) ?: [],
	];
}

/**
 * Copies (or re-copies) the domain's zone from Constellix to Route 53,
 * discarding any edits made on the Route 53 side.
 */
function captaincore_dns_route53_sync_func( WP_REST_Request $request ) {
	$domain = ( new CaptainCore\Domains )->get( (int) $request['id'] );
	if ( empty( $domain->name ) ) {
		return new WP_Error( 'not_found', 'Domain not found.', [ 'status' => 404 ] );
	}
	if ( ! CaptainCore\Remote\Route53::configured() ) {
		return new WP_Error( 'route53_not_configured', CaptainCore\Remote\Route53::MISSING_KEYS, [ 'status' => 400 ] );
	}
	$report = CaptainCore\DnsReplica::sync( $domain->name );
	if ( $report['status'] !== 'synced' ) {
		return new WP_Error( 'route53_sync_failed', $report['error'] ?: 'The copy to Route 53 did not finish.', [ 'status' => 503 ] );
	}
	return [
		'status'  => $report['status'],
		'changes' => count( $report['changes'] ),
		'skipped' => $report['skipped'],
	];
}

function captaincore_dns_route53_record_func( WP_REST_Request $request ) {
	$row = captaincore_dns_route53_row( $request['id'] );
	if ( is_wp_error( $row ) ) {
		return $row;
	}
	$method = $request->get_method();
	$action = $method === 'POST' ? 'create' : ( $method === 'DELETE' ? 'delete' : 'update' );
	$body   = [
		'type'  => $request->get_param( 'type' ),
		'name'  => $request->get_param( 'name' ),
		'value' => $request->get_param( 'value' ),
		'ttl'   => $request->get_param( 'ttl' ),
	];
	$result = CaptainCore\DnsReplica::editor_write( $row, $action, $request['record_id'] ?? null, $body );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return new WP_REST_Response( $result, $action === 'create' ? 201 : 200 );
}

function captaincore_domains_func( $request ) {
	return ( new CaptainCore\Domains() )->list();
}

function captaincore_domain_zone_func( $request ) {
	$domain_id = $request->get_param( "id" );
	$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
	if ( ! $verify ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
	return CaptainCore\Domain::zone( $domain_id );
}
function captaincore_domain_zone_import_func( $request ) {
	$domain = $request->get_param( "domain" );
	$zone   = $request->get_param( "zone" );
	$lines  = explode( "\n", $zone );
	foreach( $lines as $line ) {
	if ( str_contains( $line, "\$ORIGIN" ) ) {
		$domain = str_replace( "\$ORIGIN", "", $line );
		$domain = trim( $domain );
		$domain = trim( $domain, "." );
		}
	}
	if ( ! ( new CaptainCore\User )->has_known_role() ){
		return new WP_Error( 'token_invalid', "Invalid Token", [ 'status' => 403 ] );
	}
	return CaptainCore\Domains::records( $domain, $zone );
}

/**
 * REST API callback to get Mailgun domain status and optionally trigger verification.
 *
 * @param WP_REST_Request $request The request object.
 * @return WP_REST_Response|WP_Error The response object.
 */
function captaincore_domain_email_forwarding_status_func( WP_REST_Request $request ) {
    $domain_id = $request['id'];
    $verify    = $request->get_param('verify'); // Check if 'verify' query param is set

    // Verify user permissions for this domain
    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
    }

    $domain = ( new CaptainCore\Domains )->get( $domain_id );
    if ( empty( $domain->name ) ) {
        return new WP_Error( 'no_domain', 'Domain not found.', [ 'status' => 404 ] );
    }

    $details = empty( $domain->details ) ? (object) [] : json_decode( $domain->details );

    // If verify=true, trigger a re-check with Mailgun
    if ( $verify ) {
        // This endpoint triggers a DNS verification check in Mailgun
        \CaptainCore\Remote\Mailgun::put( "v4/domains/{$domain->name}/verify" );
    }

    // Get the domain status from Mailgun
    $mailgun_response = \CaptainCore\Remote\Mailgun::get( "v4/domains/{$domain->name}" );
    
    // Check if domain exists in Mailgun
    $domain_exists = ! empty( $mailgun_response->domain ) || ( empty( $mailgun_response->message ) || $mailgun_response->message !== "Domain not found" );
    
    // Check for MX record validity from Mailgun's receiving_dns_records
    $has_mx_record = false;
    if ( ! empty( $mailgun_response->receiving_dns_records ) ) {
        foreach ( $mailgun_response->receiving_dns_records as $record ) {
            if ( $record->record_type === 'MX' && $record->valid === 'valid' ) {
                $has_mx_record = true;
                break;
            }
        }
    }

    // Build response compatible with the frontend
    $response = (object) [
        'id'                   => $domain->name,
        'name'                 => $domain->name,
        'has_mx_record'        => $has_mx_record,
        'has_txt_record'       => true, // Mailgun doesn't require TXT for inbound routing
        'forwarding_active'    => ! empty( $details->mailgun_forwarding_id ),
        'mailgun_domain'       => $mailgun_response->domain ?? null,
        'receiving_dns_records'=> $mailgun_response->receiving_dns_records ?? [],
        'sending_dns_records'  => $mailgun_response->sending_dns_records ?? [],
        'state'                => $mailgun_response->domain->state ?? 'unknown',
    ];

    return new WP_REST_Response( $response, 200 );
}

/**
 * Fetches email forwarding logs from Mailgun for a domain.
 * This uses the root domain (e.g., example.com) for inbound/forwarding events.
 */
function captaincore_domain_email_forwarding_logs_func( WP_REST_Request $request ) {
    $domain_id = $request['id'];
    $params    = $request->get_query_params();

    // Verify user permissions for this domain
    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
    }

    $domain = ( new CaptainCore\Domains )->get( $domain_id );
    if ( empty( $domain->name ) ) {
        return new WP_Error( 'no_domain', 'Domain not found.', [ 'status' => 404 ] );
    }

    $details = empty( $domain->details ) ? (object) [] : json_decode( $domain->details );

    if ( empty( $details->mailgun_forwarding_id ) ) {
        return new WP_Error( 'forwarding_not_configured', 'Email forwarding not configured for this domain.', [ 'status' => 404 ] );
    }

    // Use the root domain name for fetching forwarding/inbound events
    $zone = $domain->name;

    // If paging URL is provided, use it directly
    if ( ! empty( $params['page_url'] ) ) {
        $response = \CaptainCore\Remote\Mailgun::page( $zone, $params['page_url'] );
    } else {
        // Fetch events - for forwarding, we want to see stored, accepted, delivered, failed events
        $event_filter = $params['event'] ?? 'stored OR accepted OR delivered OR failed';
        $response = \CaptainCore\Remote\Mailgun::get( "v3/$zone/events", [ 
            'event' => $event_filter,
            'limit' => 100 
        ] );
    }

    return new WP_REST_Response( $response, 200 );
}

/**
 * Delete email forwarding for a domain (admin only).
 * This deletes the Mailgun domain used for forwarding and all associated routes.
 */
function captaincore_domain_email_forwarding_delete_func( WP_REST_Request $request ) {
    $domain_id = $request['id'];

    // Verify user permissions for this domain
    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
    }

    $domain = ( new CaptainCore\Domains )->get( $domain_id );
    if ( empty( $domain->name ) ) {
        return new WP_Error( 'no_domain', 'Domain not found.', [ 'status' => 404 ] );
    }

    $details = empty( $domain->details ) ? (object) [] : json_decode( $domain->details );

    if ( empty( $details->mailgun_forwarding_id ) ) {
        return new WP_Error( 'forwarding_not_configured', 'Email forwarding not configured for this domain.', [ 'status' => 404 ] );
    }

    // Delete the Mailgun domain (this also deletes all routes associated with it)
    $zone = $domain->name;
    $response = \CaptainCore\Remote\Mailgun::delete( "v3/domains/$zone" );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    // Update local domain details to remove forwarding info
    unset( $details->mailgun_forwarding_id );
    
    // Update the domain in the database
    ( new CaptainCore\Domains )->update( [ 'details' => json_encode( $details ) ], [ 'domain_id' => $domain_id ] );

    // Get updated domain for response
    $updated_domain = ( new CaptainCore\Domains )->get( $domain_id );

    return new WP_REST_Response( [
        'message' => 'Email forwarding deleted successfully.',
        'domain'  => [
            'domain_id' => $domain_id,
            'name'      => $domain->name,
            'details'   => json_decode( $updated_domain->details ),
        ],
    ], 200 );
}

function captaincore_recipes_func( $request ) {
	return ( new CaptainCore\Recipes() )->list();
}

function captaincore_recipes_delete_func( $request ) {
	// Cast before the ownership check, not after. recipe_id is a bigint column,
	// so MySQL coerces "5 --flag" to 5 and Recipes::verify() would pass on the
	// caller's own recipe while the untouched string carried on into the CLI
	// command. The route regex is no help: WP_REST_Request resolves a JSON body
	// ahead of the URL segment, and DELETE accepts a body.
	$recipe_id = (int) $request->get_param( "id" );
	if ( $recipe_id <= 0 ) {
		return new WP_Error( 'invalid_recipe', "Invalid recipe.", [ 'status' => 400 ] );
	}
	if ( ! ( new CaptainCore\Recipes )->verify( $recipe_id ) ) {
		return new WP_Error( 'permission_denied', "You do not have permission to delete this recipe.", [ 'status' => 403 ] );
	}

	$result = ( new CaptainCore\Recipes )->delete( $recipe_id );

	if ( $result ) {
		CaptainCore\Run::CLI( [ 'recipe', 'delete', (string) $recipe_id ] );
		return;
	}

	return new WP_Error( 'delete_failed', "Failed to delete recipe.", [ 'status' => 500 ] );
}

function captaincore_recipes_create_func( WP_REST_Request $request ) {
	$recipe   = (object) $request->get_json_params();
	$user     = new CaptainCore\User;
	$time_now = date( 'Y-m-d H:i:s' );

	$new_recipe = [
		'user_id'    => get_current_user_id(),
		'title'      => $recipe->title,
		'updated_at' => $time_now,
		'created_at' => $time_now,
		'content'    => $recipe->content,
		'public'     => 0,
	];

	if ( $user->is_admin() && isset( $recipe->public ) ) {
		$new_recipe['public'] = $recipe->public;
	}

	$db_recipes = new CaptainCore\Recipes();
	$recipe_id  = $db_recipes->insert( $new_recipe );

	$recipe_data = ( new CaptainCore\Recipes )->get( $recipe_id );
	$encoded     = base64_encode( json_encode( $recipe_data ) );
	CaptainCore\Run::CLI( "recipe add $encoded --format=base64" );

	return $db_recipes->list();
}

function captaincore_recipes_update_func( WP_REST_Request $request ) {
	$recipe   = (object) $request->get_json_params();
	$user     = new CaptainCore\User;
	$time_now = date( 'Y-m-d H:i:s' );
	$user_id  = get_current_user_id();

	// Authorize against the STORED recipe owner (route id), not a client-supplied
	// user_id in the request body. Recipes::verify() admin-bypasses internally.
	if ( ! ( new CaptainCore\Recipes )->verify( $request['id'] ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$recipe_update = [
		'title'      => $recipe->title,
		'updated_at' => $time_now,
		'content'    => $recipe->content,
		'public'     => 0,
	];

	if ( $user->is_admin() && isset( $recipe->public ) ) {
		$recipe_update['public'] = $recipe->public;
	}

	$db_recipes = new CaptainCore\Recipes();
	$db_recipes->update( $recipe_update, [ "recipe_id" => $request['id'] ] );

	$recipe_data = ( new CaptainCore\Recipes )->get( $request['id'] );
	$encoded     = base64_encode( json_encode( $recipe_data ) );
	CaptainCore\Run::CLI( "recipe add $encoded --format=base64" );

	return $db_recipes->list();
}

function captaincore_running_func( $request ) {

	$current_user = wp_get_current_user();
	$role_check   = in_array( 'administrator', $current_user->roles );

	// Checks for a current user. If admin found pass
	if ( $current_user && $role_check ) {

		if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
			add_filter( 'https_ssl_verify', '__return_false' );
		}

		$data = [ 
			'timeout' => 45,
			'headers' => [
				'Content-Type' => 'application/json; charset=utf-8', 
				'token'        => captaincore_get_cli_token()
			],
			'body'        => json_encode( [ "command" => "running list" ] ), 
			'method'      => 'POST', 
			'data_format' => 'body' 
		];

		// Add command to dispatch server
		$response  = wp_remote_post( captaincore_cli_address() . "/run", $data );
		$processes = json_decode( $response["body"]);

		if ( is_array( $processes ) ) {
			usort( $processes, function($a, $b) { return strcmp($b->created_at, $a->created_at); });
		} else {
			$processes = [];
		}

		return $processes;

	} 

	return [];
}

function captaincore_progress_func( $request ) {
	if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
		add_filter( 'https_ssl_verify', '__return_false' );
	}

	$response = wp_remote_get( captaincore_cli_address() . "/progress", [
		'timeout' => 15,
		'headers' => [
			'token' => captaincore_get_cli_token(),
		],
	]);

	if ( is_wp_error( $response ) ) {
		return [];
	}

	$body = json_decode( $response['body'] );

	if ( is_array( $body ) ) {
		return $body;
	}

	return [];
}

function captaincore_progress_kill_func( $request ) {
	$pid = $request['pid'];

	if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
		add_filter( 'https_ssl_verify', '__return_false' );
	}

	$response = wp_remote_request( captaincore_cli_address() . "/progress/{$pid}", [
		'timeout' => 15,
		'method'  => 'DELETE',
		'headers' => [
			'token' => captaincore_get_cli_token(),
		],
	]);

	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'kill_failed', 'Failed to kill process', [ 'status' => 500 ] );
	}

	return json_decode( $response['body'] );
}

function captaincore_progress_detail_func( $request ) {
	$pid = $request['pid'];

	if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
		add_filter( 'https_ssl_verify', '__return_false' );
	}

	$response = wp_remote_get( captaincore_cli_address() . "/progress/{$pid}", [
		'timeout' => 15,
		'headers' => [
			'token' => captaincore_get_cli_token(),
		],
	]);

	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'detail_failed', 'Failed to fetch progress detail', [ 'status' => 500 ] );
	}

	return json_decode( $response['body'] );
}

function captaincore_site_phpmyadmin_func( $request ) {
	$site_id     = $request['id'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$environment = $request['environment'];
	$site        = new CaptainCore\Site( $site_id, $environment );
	return $site->fetch_phpmyadmin();
}

/**
 * REST Callback: Get Push Targets for a specific environment
 */
function captaincore_get_push_targets_func( WP_REST_Request $request ) {
	$site_id        = (int) $request['site_id'];
	$environment_id = (int) $request['environment_id'];

	// Verify permission for the source site
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied for source site.', [ 'status' => 403 ] );
	}

	$source_site = CaptainCore\Sites::get( $site_id );
	if ( ! $source_site ) {
		return new WP_Error( 'no_provider', 'Source site has no provider configured.', [ 'status' => 400 ] );
	}

	$provider = new CaptainCore\Provider( $source_site->provider );
	$response = $provider->get_push_targets( $site_id, $environment_id );

	if ( is_wp_error( $response ) ) {
		return $response;
	}
	
	return new WP_REST_Response( $response, 200 );
}


/**
 * REST Callback: Initiate Environment Push
 */
function captaincore_push_environment_func( WP_REST_Request $request ) {
	$params = $request->get_json_params();

	$source_environment_id   = (int) $params['source_environment_id']; // CaptainCore Environment ID
	$target_environment_id   = (int) $params['target_environment_id']; // CaptainCore Environment ID

	// Get source environment and site to find the provider
	$source_env  = CaptainCore\Environments::get( $source_environment_id );
	$target_env  = CaptainCore\Environments::get( $target_environment_id );
	if ( ! $source_env ) {
		return new WP_Error( 'invalid_source', 'Invalid source environment.', [ 'status' => 400 ] );
	}
	if ( ! $target_env ) {
		return new WP_Error( 'invalid_target', 'Invalid target environment.', [ 'status' => 400 ] );
	}

	$source_site = CaptainCore\Sites::get( $source_env->site_id );
	$target_site = CaptainCore\Sites::get( $target_env->site_id );
	if ( ! $source_site ) {
		return new WP_Error( 'no_site', 'Source site not found.', [ 'status' => 400 ] );
	}
	if ( ! $target_site ) {
		return new WP_Error( 'no_site', 'Target site not found.', [ 'status' => 400 ] );
	}

	// Verify permission for the source site
	if ( ! captaincore_verify_permissions( $source_site->site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied for source site.', [ 'status' => 403 ] );
	}
	if ( ! captaincore_verify_permissions( $target_site->site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied for target site.', [ 'status' => 403 ] );
	}

	// Use the Provider class instance
	$provider = new CaptainCore\Provider( $source_site->provider );

	// Call the push_environment method
	$response = $provider->push_environment( $source_environment_id, $target_environment_id );

	if ( is_wp_error( $response ) ) {
		return $response; // Propagate WP_Error
	}

	// Check Kinsta API response structure for success/operation_id
	if ( isset( $response->operation_id ) ) {
		// Add action for tracking
		 $action_details = (object) [
			"command"                   => "push_environment",
			"message"                   => "Pushing {$source_site->name} ({$source_env->environment}) to target environment",
			"source_site_id"            => $source_site->site_id,
			"source_environment_id"     => $source_environment_id,
			"target_environment_id" 	=> $target_environment_id,
			// The browser syncs the overwritten target once the push lands.
			"target_site_id"            => $target_site->site_id,
			"target_environment"        => $target_env->environment,
			"target_name"               => $target_site->name,
			"provider_id"               => $source_site->provider_id,
		];
		// Assumes Kinsta for now, this part could also be abstracted
		CaptainCore\Providers\Kinsta::add_action( $response->operation_id, $action_details );

		return new WP_REST_Response( [ 'operation_id' => $response->operation_id, 'message' => $response->message ?? 'Push operation started.' ], 202 ); // Accepted
	} elseif ( isset( $response->message ) ) {
		 return new WP_REST_Response( [ 'message' => $response->message ], 200 );
	} else {
		return new WP_Error( 'api_error', 'Unexpected response from provider API during push.', [ 'status' => 500, 'details' => $response ] );
	}
}

/**
 * REST Callback: List Environments
 */
function captaincore_environments_func( WP_REST_Request $request ) {

	global $wpdb;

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
	$source_environment_id = $request->get_param( 'source_environment_id' );
	$where_clauses = [
		$wpdb->prepare( "s.provider = %s", "kinsta" ),
		$wpdb->prepare( "s.status = %s", "active" ),
	];
	if ( ! empty( $source_environment_id ) ) {
		$where_clauses[] = $wpdb->prepare( "e.environment_id != %d", $source_environment_id );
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

function captaincore_site_magiclogin_func( $request ) {
	$site_id     = $request['id'];
	$user_id     = $request['user_id'];
	$environment = $request['environment'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$environment_id = ( new CaptainCore\Site( $site_id ) )->fetch_environment_id( $environment );
	$environment    = ( new CaptainCore\Environments )->get( $environment_id );
	$current_email  = ( new CaptainCore\User )->fetch()["email"];
	$users          = json_decode( $environment->users );
	$target_url     = $environment->home_url;

	// WordPress in a subdirectory serves wp-admin from the site address
	// (siteurl), not the home address. Follow it only on the same host, so the
	// signed token still goes nowhere the home address would not send it.
	$site_url = json_decode( $environment->details ?? '' )->site_url ?? '';
	if ( preg_match( '#^https?://#i', $site_url ) && strcasecmp( (string) wp_parse_url( $site_url, PHP_URL_HOST ), (string) wp_parse_url( $target_url, PHP_URL_HOST ) ) === 0 ) {
		$target_url = untrailingslashit( $site_url );
	}

	// A multisite subsite (?blog=<id>) or a WP Freighter tenant (?tenant=<id>)
	// signs in on its own URL with its own administrators, both read from the
	// environment details sync-data stored. The URL never comes from the
	// request: the signed token is only ever sent to an address the CLI
	// reported for this environment. Every subsite and tenant shares the
	// install's wp-config, so the helper there accepts the same signature.
	$blog_id   = absint( $request->get_param( 'blog' ) );
	$tenant_id = absint( $request->get_param( 'tenant' ) );
	if ( $blog_id || $tenant_id ) {
		$details = json_decode( $environment->details ?? '' );
		$target  = null;
		$admins  = [];
		if ( $blog_id ) {
			foreach ( (array) ( $details->network_sites->sites ?? [] ) as $b ) {
				if ( (int) ( $b->id ?? 0 ) === $blog_id ) {
					$target = $b;
					break;
				}
			}
			$admins = array_merge( (array) ( $target->admins ?? [] ), (array) ( $details->network_sites->super_admins ?? [] ) );
		} else {
			if ( ( $details->freighter->role ?? '' ) === 'host' ) {
				foreach ( (array) ( $details->freighter->tenants ?? [] ) as $t ) {
					if ( (int) ( $t->id ?? 0 ) === $tenant_id ) {
						$target = $t;
						break;
					}
				}
			}
			$admins = (array) ( $target->admins ?? [] );
		}
		$url = $target->url ?? '';
		if ( ! $target || ! preg_match( '#^https?://#i', $url ) ) {
			return new WP_Error( 'magiclogin_unknown_site', 'That site is not in the last sync for this environment.', [ 'status' => 404 ] );
		}
		if ( empty( $admins ) ) {
			return new WP_Error( 'magiclogin_no_admin', 'No administrator is known for that site.', [ 'status' => 409 ] );
		}
		$target_url = untrailingslashit( $url );
		$user_id    = '';
		$users      = array_map( function ( $a ) {
			return (object) [ 'ID' => 0, 'user_login' => $a->login ?? '', 'user_email' => $a->email ?? '', 'roles' => 'administrator' ];
		}, $admins );
	}

	// Match user by ID
	if ( ! empty( $user_id ) ) {
		foreach ( $users as $user ) {
			if ( $user->ID == $user_id ) {
				$login = $user->user_login;
				break;
			}
		}
	}

	// Attempt to match current user to WordPress user
	if ( empty( $login ) ) {
		foreach ( $users as $user ) {
			if ( strpos( $user->roles, 'administrator' ) !== false && $user->user_email == $current_email ) {
				$login = $user->user_login;
				break;
			}
		}
	}

	if ( empty( $login ) ) {
		$parts = explode('@', $current_email);
		$current_user_domain = array_pop($parts);
		// Attempt to match current user to a similar WordPress user
		foreach ( $users as $user ) {
			$parts = explode('@', $user->user_email);
			$user_domain = array_pop($parts);
			if ( strpos( $user->roles, 'administrator') !== false && $user_domain == $current_user_domain ) {
				$login = $user->user_login;
				break;
			}
		}

		// Select random WordPress admin with same first name
		if ( empty( $login ) ) {
			$parts = explode('@', $current_email);
			$current_email_name = array_shift($parts);
			foreach ( $users as $user ) {
				$parts = explode('@', $user->user_email);
				$user_email_name = array_shift($parts);
				if ( strpos( $user->roles, 'administrator' ) !== false && $user_email_name == $current_email_name ) {
					$login = $user->user_login;
					break;
				}
			}
		}

		// Select random WordPress admin
		if ( empty( $login ) ) { 
			foreach ( $users as $user ) {
				if ( strpos( $user->roles, 'administrator' ) !== false ) {
					$login = $user->user_login;
					break;
				}
			}
		}
	}

	// Password protection at our edge (HTTP basic auth) answers 401 before
	// WordPress sees the request, so pass it with the password the Manager
	// keeps. Only to a hostname that environment's config serves.
	$basic_auth  = CaptainCore\HostConfigs::basic_auth( $environment );
	$target_host = strtolower( (string) wp_parse_url( $target_url, PHP_URL_HOST ) );
	$auth_header = ( $basic_auth['state'] === 'ok' && in_array( $target_host, array_map( 'strtolower', $basic_auth['hostnames'] ), true ) ) ? $basic_auth['header'] : '';

	// Signed per attempt: the helper rejects a timestamp older than 30s, and
	// a helper install between attempts can take longer than that.
	$request_login = function () use ( $environment, $login, $target_url, $auth_header ) {
		$timestamp = time();
		$args      = [
			"timeout" => 45,
			"body"    => json_encode( [
					"command"    => "login",
					"user_login" => $login,
					"token"      => hash_hmac( 'sha256', (string) $timestamp, $environment->token ),
					"timestamp"  => $timestamp,
				] ),
			"method"    => 'POST',
		];
		if ( $auth_header !== '' ) {
			$args["headers"] = [ 'Authorization' => $auth_header ];
		}
		// This is the one request that carries a token capable of minting an admin
		// session and receives a working login URL back, so it verifies TLS like
		// every other outbound call - relaxed only under the debug constant.
		if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
			$args["sslverify"] = false;
		}
		return wp_remote_post( "{$target_url}/wp-admin/admin-ajax.php?action=captaincore_quick_login", $args );
	};

	// No helper answering there: admin-ajax replies 400 when nothing handles
	// the action (a stub helper, or none at all). The sync says so up front
	// for a tenant. Operators get one automatic install of the helper through
	// the CLI server, then a retry; `--tenant` runs it inside a Freighter
	// tenant of the host, and a subsite shares its network's mu-plugins.
	$tenant_needs_helper = $tenant_id && empty( $target->helper );
	$response            = $tenant_needs_helper ? null : $request_login();
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'magiclogin_failed', $response->get_error_message(), [ 'status' => 502 ] );
	}
	if ( $tenant_needs_helper || wp_remote_retrieve_response_code( $response ) === 400 ) {
		if ( ! ( new CaptainCore\User )->is_admin() ) {
			return new WP_Error( 'magiclogin_no_helper', 'The CaptainCore helper is not installed on that site. Ask an administrator to sign in once to install it.', [ 'status' => 409 ] );
		}
		$installed = captaincore_install_helper( $site_id, $environment, $tenant_id );
		if ( is_wp_error( $installed ) ) {
			return $installed;
		}
		$response = $request_login();
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'magiclogin_failed', $response->get_error_message(), [ 'status' => 502 ] );
		}
	}
	if ( wp_remote_retrieve_response_code( $response ) === 401 ) {
		if ( $basic_auth['state'] === 'missing' ) {
			return new WP_Error( 'magiclogin_password_protected', 'This site is password protected, and CaptainCore does not have a copy of that password yet. Save the password again under Hosting, Access so magic login can pass it.', [ 'status' => 409 ] );
		}
		return new WP_Error( 'magiclogin_password_protected', 'This site is password protected, and the password CaptainCore has was refused.', [ 'status' => 409 ] );
	}
	$login_url = trim( wp_remote_retrieve_body( $response ) );
	return $login_url;
}

/**
 * Install the CaptainCore helper on an environment, or inside one WP Freighter
 * tenant of it, by running the deploy-helper remote script through the CLI
 * server, then record it on the tenant row so the next login skips this.
 *
 * @return true|WP_Error
 */
function captaincore_install_helper( $site_id, $environment, $tenant_id = 0 ) {
	$site = CaptainCore\Sites::get( $site_id );
	if ( ! $site || ! preg_match( '/^[a-z0-9_]+$/i', (string) $site->site ) ) {
		return new WP_Error( 'helper_install_failed', 'Unknown site.', [ 'status' => 404 ] );
	}
	$env_name = CaptainCore\Run::safe_environment( $environment->environment );
	$argv     = [ 'ssh', "{$site->site}-{$env_name}", '--script=deploy-helper' ];
	if ( $tenant_id ) {
		$argv[] = '--tenant=' . absint( $tenant_id );
	}
	$result = CaptainCore\Run::execute( $argv );
	$output = is_array( $result ) ? (string) ( $result['response'] ?? '' ) : '';
	if ( is_wp_error( $result ) || strpos( $output, 'captaincore-helper.php' ) === false ) {
		return new WP_Error( 'helper_install_failed', 'Could not install the CaptainCore helper' . ( $tenant_id ? " on tenant {$tenant_id}" : '' ) . '.', [ 'status' => 502 ] );
	}
	if ( $tenant_id ) {
		$details = json_decode( $environment->details ?? '' );
		foreach ( (array) ( $details->freighter->tenants ?? [] ) as $t ) {
			if ( (int) ( $t->id ?? 0 ) === (int) $tenant_id ) {
				$t->helper = true;
			}
		}
		if ( $details ) {
			( new CaptainCore\Environments )->update( [ 'details' => wp_json_encode( $details ) ], [ 'environment_id' => $environment->environment_id ] );
		}
	}
	return true;
}

function captaincore_processes_func( $request ) {
	return ( new CaptainCore\Processes )->list();
}

function captaincore_processes_create_func( WP_REST_Request $request ) {
	$process             = (object) $request->get_json_params();
	$timenow             = date( 'Y-m-d H:i:s' );
	$process->user_id    = get_current_user_id();
	$process->created_at = $timenow;
	$process->updated_at = $timenow;
	unset( $process->show );
	$process_id       = ( new CaptainCore\Processes )->insert( (array) $process );
	$process_inserted = ( new CaptainCore\Processes )->get( $process_id );
	return $process_inserted;
}

function captaincore_processes_get_func( WP_REST_Request $request ) {
	$process = ( new CaptainCore\Process( $request['id'] ) )->get();
	if ( ! $process ) {
		return new WP_Error( 'not_found', 'Process not found.', [ 'status' => 404 ] );
	}
	return $process;
}

function captaincore_processes_get_raw_func( WP_REST_Request $request ) {
	$process = ( new CaptainCore\Processes )->get( $request['id'] );
	if ( ! $process ) {
		return new WP_Error( 'not_found', 'Process not found.', [ 'status' => 404 ] );
	}
	$process->roles = (int) $process->roles;
	return $process;
}

function captaincore_processes_update_func( WP_REST_Request $request ) {
	$process              = (object) $request->get_json_params();
	$process->name        = str_replace( "\'", "'", $process->name );
	$process->description = str_replace( "\'", "'", $process->description );
	$process->updated_at  = date( 'Y-m-d H:i:s' );
	( new CaptainCore\Processes )->update( (array) $process, [ "process_id" => $request['id'] ] );
	$process_updated = ( new CaptainCore\Processes )->get( $request['id'] );
	return $process_updated;
}

function captaincore_users_func( $request ) {
	
	$current_user = wp_get_current_user();
	$role_check   = in_array( 'administrator', $current_user->roles );

	// Checks for a current user. If admin found pass
	if ( $current_user && $role_check ) {
		return ( new CaptainCore\Users() )->list();
	} 
	return [];

}

function captaincore_users_create_func( WP_REST_Request $request ) {
	$account  = (object) $request->get_json_params();
	$response = (object) [];
	$errors   = [];

	if ( empty( $account->login ) ) {
		$errors[] = "Username name can't be empty.";
	}

	if ( ! empty( $account->login ) && username_exists( $account->login ) ) {
		$errors[] = "Username is taken.";
	}

	if ( ! filter_var( $account->email, FILTER_VALIDATE_EMAIL ) ) {
		$errors[] = "Email address is not valid.";
	}

	if ( filter_var( $account->email, FILTER_VALIDATE_EMAIL ) && email_exists( $account->email ) ) {
		$existing = get_user_by( 'email', $account->email );
		if ( $existing && ! ( new CaptainCore\User( $existing->ID, true ) )->has_known_role() ) {
			$errors[] = "Email address already exists as an email subscriber. Edit that user to assign accounts and send a welcome email.";
		} else {
			$errors[] = "Email address is taken.";
		}
	}

	if ( count( $errors ) == 0 ) {
		$result = wp_insert_user( [
			'first_name' => $account->first_name,
			'last_name'  => $account->last_name,
			'user_email' => $account->email,
			'user_login' => $account->login,
			'user_pass'  => wp_generate_password( 24 ),
			'role'       => 'subscriber',
		] );
		if ( is_wp_error( $result ) ) {
			$errors[] = $result->get_error_message();
		} else {
			( new CaptainCore\User( $result, true ) )->assign_accounts( $account->account_ids );
			CaptainCore\Mailer::notify_new_user( $result );
		}
	}

	if ( count( $errors ) > 0 ) {
		$response->errors = $errors;
	}

	return $response;
}

function captaincore_users_get_func( WP_REST_Request $request ) {
	$user = new CaptainCore\User( $request['id'], true );
	return $user->fetch();
}

function captaincore_users_update_func( WP_REST_Request $request ) {
	$value    = $request->get_json_params();
	$response = ( new CaptainCore\Users )->update( $value );
	return $response;
}

function captaincore_users_welcome_func( WP_REST_Request $request ) {
	$user_id = (int) $request['id'];
	$wp_user = get_user_by( 'ID', $user_id );
	if ( ! $wp_user ) {
		return new WP_Error( 'not_found', 'User not found.', [ 'status' => 404 ] );
	}
	$cc_user  = new CaptainCore\User( $user_id, true );
	$promoted = $cc_user->ensure_known_role();
	$result   = CaptainCore\Mailer::notify_new_user( $user_id );
	if ( is_wp_error( $result ) ) {
		return new WP_Error( 'welcome_failed', $result->get_error_message(), [ 'status' => 400 ] );
	}
	if ( ! $result ) {
		return new WP_Error( 'welcome_failed', 'Could not send welcome email.', [ 'status' => 500 ] );
	}
	$fresh = get_user_by( 'ID', $user_id );
	return [
		'sent'     => true,
		'user_id'  => $user_id,
		'email'    => $wp_user->user_email,
		'promoted' => $promoted,
		'roles'    => $fresh ? array_values( (array) $fresh->roles ) : [],
	];
}

function captaincore_me_profile_update_func( WP_REST_Request $request ) {
	$user_id  = get_current_user_id();
	$account  = (object) $request->get_json_params();
	$response = (object) [];
	$errors   = [];

	if ( empty( $account->display_name ) ) {
		$errors[] = "Display name can't be empty.";
	}

	if ( ! filter_var( $account->email, FILTER_VALIDATE_EMAIL ) ) {
		$errors[] = "Email address is not valid.";
	}

	if ( ! empty( $account->new_password ) ) {
		$password = $account->new_password;
		if ( strlen( $password ) < 8 ) {
			$errors[] = "Password too short!";
		}
		if ( ! preg_match( "#[0-9]+#", $password ) ) {
			$errors[] = "Password must include at least one number!";
		}
		if ( ! preg_match( "#[a-zA-Z]+#", $password ) ) {
			$errors[] = "Password must include at least one letter!";
		}
	}

	if ( count( $errors ) == 0 ) {
		$update = [
			'ID'           => $user_id,
			'display_name' => $account->display_name,
			'user_email'   => $account->email,
		];
		// Optional — only written when the payload carries them, so older
		// clients that omit the fields can't blank stored names.
		if ( isset( $account->first_name ) ) {
			$update['first_name'] = sanitize_text_field( $account->first_name );
		}
		if ( isset( $account->last_name ) ) {
			$update['last_name'] = sanitize_text_field( $account->last_name );
		}
		$result = wp_update_user( $update );
		if ( is_wp_error( $result ) ) {
			$errors[] = $result->get_error_message();
		}
	}

	if ( count( $errors ) == 0 && ! empty( $account->new_password ) ) {
		$result = wp_update_user( [
			'ID'        => $user_id,
			'user_pass' => $account->new_password,
		] );
		if ( is_wp_error( $result ) ) {
			$errors[] = $result->get_error_message();
		}
	}

	if ( count( $errors ) > 0 ) {
		$response->errors = $errors;
	}

	$response->profile = $account;
	unset( $response->profile->new_password );
	return $response;
}

/**
 * True if an invite row is still usable: not already accepted and created within
 * the validity window (default 14 days; override with CAPTAINCORE_INVITE_TTL_DAYS,
 * 0 disables expiry). Invite tokens are single-use capabilities — without this an
 * accepted/leaked link stays valid forever.
 */
function captaincore_invite_is_valid( $invite ) {
	if ( empty( $invite ) ) {
		return false;
	}
	if ( ! empty( $invite->accepted_at ) && $invite->accepted_at !== '0000-00-00 00:00:00' ) {
		return false;
	}
	$ttl_days = defined( 'CAPTAINCORE_INVITE_TTL_DAYS' ) ? (int) CAPTAINCORE_INVITE_TTL_DAYS : 14;
	if ( $ttl_days > 0 && ! empty( $invite->created_at ) ) {
		$created = strtotime( $invite->created_at );
		if ( $created && ( time() - $created ) > ( $ttl_days * DAY_IN_SECONDS ) ) {
			return false;
		}
	}
	return true;
}

function captaincore_invites_get_func( WP_REST_Request $request ) {
	$invite  = (object) $request->get_params();

	if ( empty( $invite->account ) || empty( $invite->token ) ) {
		return new WP_Error( 'missing_params', 'Both account and token parameters are required.', [ 'status' => 400 ] );
	}

	$invites = new CaptainCore\Invites();
	$results = $invites->where( [
		"account_id" => $invite->account,
		"token"      => $invite->token,
	] );
	if ( count( $results ) == "1" && captaincore_invite_is_valid( $results[0] ) ) {
		$account = new CaptainCore\Account( $invite->account, true );
		return $account->fetch();
	}
	return new WP_Error( 'not_found', 'Invite not found or expired.', [ 'status' => 404 ] );
}

function captaincore_invites_accept_func( WP_REST_Request $request ) {
	$invite  = (object) $request->get_json_params();
	$invites = new CaptainCore\Invites();
	$results = $invites->where( [
		"account_id" => $invite->account,
		"token"      => $invite->token,
	] );

	if ( count( $results ) == "1" && captaincore_invite_is_valid( $results[0] ) ) {
		// The invite is addressed to an email, so the account it grants belongs
		// to whoever owns that address - not simply to whoever presents the
		// token. Without this, a token seen by anyone else joins them instead.
		$current_email = strtolower( trim( (string) wp_get_current_user()->user_email ) );
		$invited_email = strtolower( trim( (string) ( $results[0]->email ?? '' ) ) );
		if ( $invited_email === '' || $current_email !== $invited_email ) {
			return new WP_Error( 'permission_denied', 'This invite was sent to a different email address.', [ 'status' => 403 ] );
		}
		$user       = new CaptainCore\User;
		$accounts   = $user->accounts();
		$accounts[] = $invite->account;
		$user->assign_accounts( array_unique( $accounts ) );

		// Set level from invite record
		$invite_level = ! empty( $results[0]->level ) ? $results[0]->level : 'full';
		$accountuser  = new CaptainCore\AccountUser();
		$au_records   = $accountuser->where( [ "user_id" => $user->user_id(), "account_id" => $invite->account ] );
		if ( ! empty( $au_records ) ) {
			$accountuser->update( [ "level" => $invite_level ], [ "account_user_id" => $au_records[0]->account_user_id ] );
		}

		$account = new CaptainCore\Account( $invite->account );
		$account->calculate_totals();

		$invite_obj = new CaptainCore\Invite( $results[0]->invite_id );
		$invite_obj->mark_accepted();

		return [ 'success' => true ];
	}
	return new WP_Error( 'not_found', 'Invite not found.', [ 'status' => 404 ] );
}

function captaincore_accounts_remove_user_func( WP_REST_Request $request ) {
	$user_id    = intval( $request['user_id'] );
	$account_id = intval( $request['id'] );

	$user = new CaptainCore\User;
	if ( ! $user->is_admin() && ! $user->verify_accounts( [ $account_id ] ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	if ( ! $user->is_admin() && $user->account_level( $account_id ) !== 'full-billing' ) {
		return new WP_Error( 'permission_denied', 'Only billing owners can remove users.', [ 'status' => 403 ] );
	}

	// Prevent removing the billing owner
	$account_record  = ( new CaptainCore\Accounts )->get( $account_id );
	$plan            = empty( $account_record->plan ) ? (object) [] : json_decode( $account_record->plan );
	$billing_user_id = ! empty( $plan->billing_user_id ) ? (int) $plan->billing_user_id : 0;
	if ( $user_id === $billing_user_id ) {
		return new WP_Error( 'permission_denied', 'Cannot remove the billing owner. Transfer ownership first.', [ 'status' => 403 ] );
	}

	$target_user = new CaptainCore\User( $user_id, true );
	$account_ids = $target_user->accounts();
	if ( empty( $account_ids ) ) {
		$account_ids = [];
	}
	if ( ( $key = array_search( $account_id, $account_ids ) ) !== false ) {
		unset( $account_ids[ $key ] );
	}
	( new CaptainCore\User( $user_id, true ) )->assign_accounts( array_unique( $account_ids ) );

	$account = new CaptainCore\Account( $account_id );
	$account->calculate_totals();

	return [ 'success' => true ];
}

function captaincore_accounts_update_user_level_func( WP_REST_Request $request ) {
	$account_id     = intval( $request['id'] );
	$target_user_id = intval( $request['user_id'] );
	$new_level      = $request->get_param( 'level' );

	$user = new CaptainCore\User;
	if ( ! $user->is_admin() && ! $user->verify_accounts( [ $account_id ] ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	if ( ! $user->is_admin() && $user->account_level( $account_id ) !== 'full-billing' ) {
		return new WP_Error( 'permission_denied', 'Only billing owners can change user levels.', [ 'status' => 403 ] );
	}

	$valid_levels = [ 'full-billing', 'full', 'sites-only', 'domains-only' ];
	if ( ! in_array( $new_level, $valid_levels ) ) {
		return new WP_Error( 'invalid_level', 'Invalid access level.', [ 'status' => 400 ] );
	}

	if ( ! $user->is_admin() && $user->user_id() == $target_user_id ) {
		return new WP_Error( 'permission_denied', 'You cannot change your own access level.', [ 'status' => 403 ] );
	}

	// Prevent changing the billing owner's level directly
	$account  = ( new CaptainCore\Accounts )->get( $account_id );
	$plan     = empty( $account->plan ) ? (object) [] : json_decode( $account->plan );
	$billing_user_id = ! empty( $plan->billing_user_id ) ? (int) $plan->billing_user_id : 0;

	if ( $target_user_id === $billing_user_id ) {
		return new WP_Error( 'permission_denied', 'Cannot change the billing owner\'s level. Transfer ownership to another user instead.', [ 'status' => 403 ] );
	}

	$accountuser = new CaptainCore\AccountUser();
	$records     = $accountuser->where( [ "user_id" => $target_user_id, "account_id" => $account_id ] );
	if ( empty( $records ) ) {
		return new WP_Error( 'not_found', 'User not found in this account.', [ 'status' => 404 ] );
	}

	// If promoting to full-billing, transfer ownership from current billing user
	if ( $new_level === 'full-billing' ) {
		$plan->billing_user_id = $target_user_id;
		( new CaptainCore\Accounts )->update( [ "plan" => json_encode( $plan ) ], [ "account_id" => $account_id ] );
		// Downgrade previous billing owner to full
		if ( $billing_user_id > 0 ) {
			$old_owner = $accountuser->where( [ "user_id" => $billing_user_id, "account_id" => $account_id ] );
			if ( ! empty( $old_owner ) ) {
				$accountuser->update( [ "level" => "full" ], [ "account_user_id" => $old_owner[0]->account_user_id ] );
			}
		}
	}

	$accountuser->update( [ "level" => $new_level ], [ "account_user_id" => $records[0]->account_user_id ] );

	return [ 'success' => true, 'level' => $new_level ];
}

function captaincore_invoices_get_func( WP_REST_Request $request ) {
	$order            = wc_get_order( $request['id'] );
	if ( ! $order ) {
		return new WP_Error( 'not_found', 'Invoice not found.', [ 'status' => 404 ] );
	}
	$user = new CaptainCore\User();
	if ( ! $user->is_admin() ) {
		// Ownership: the WooCommerce customer on the order, or a member of the
		// account it was billed to. The customer check leads — most orders
		// never received the captaincore_account_id meta, which 403'd rightful
		// owners on the meta-only check.
		$is_customer = (int) $order->get_customer_id() === get_current_user_id();
		$account_id  = $order->get_meta( 'captaincore_account_id' );
		if ( ! $is_customer && ( ! $account_id || ! $user->verify_accounts( [ $account_id ] ) ) ) {
			return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
		}
	}
	$order_data       = (object) $order->get_data();
	$order_items      = $order->get_items( apply_filters( 'woocommerce_purchase_order_item_types', 'line_item' ) );
	$is_admin         = $user->is_admin();
	$order_line_items = [];
	foreach ( $order_items as $item_id => $item ) {
		$order_line_items[] = [
			"name"        => $item->get_name(),
			"quantity"    => $item->get_quantity(),
			"description" => $item->get_meta_data(),
			"total"       => $order->get_formatted_line_subtotal( $item ),
		];
	}

	$refunds        = $order->get_refunds();
	$refund_records = [];
	foreach ( $refunds as $item ) {
		$refund_by     = (int) $item->get_refunded_by();
		$refund_user   = $refund_by ? get_userdata( $refund_by ) : false;
		$refund_date   = $item->get_date_created();
		$refund_reason = (string) $item->get_reason();
		$row           = [
			"name"          => "Refund",
			"quantity"      => "1",
			"description"   => $refund_reason !== '' ? $refund_reason : $item->get_post_title(),
			"total"         => "-" . $item->get_formatted_refund_amount(),
			"is_refund"     => true,
			"refund_date"   => $refund_date ? $refund_date->getTimestamp() : null,
			"refund_reason" => $refund_reason,
		];
		if ( $is_admin ) {
			$row["refund_id"] = $item->get_id();
			$row["refund_by"] = $refund_user ? $refund_user->display_name : '';
			$refund_records[] = [
				"id"     => $item->get_id(),
				"date"   => $refund_date ? $refund_date->getTimestamp() : null,
				"amount" => (float) $item->get_amount(),
				"reason" => $refund_reason,
				"by"     => $refund_user ? $refund_user->display_name : '',
			];
		}
		$order_line_items[] = $row;
		$order_data->total  = $order_data->total - $item->get_amount();
	}

	$payment_method_title = $order->get_payment_method_title();
	if ( empty( $payment_method_title ) ) {
		$payment_gateways     = WC()->payment_gateways->payment_gateways();
		$payment_method       = $order->get_payment_method();
		$payment_method_title = isset( $payment_gateways[ $payment_method ] ) ? $payment_gateways[ $payment_method ]->get_title() : "Check";
	}
	$payment_method_string = sprintf(
		__( 'Payment via %s', 'woocommerce' ),
		esc_html( $payment_method_title )
	);

	$paid_on = '';
	if ( $order->get_date_paid() ) {
		$paid_on = sprintf(
			__( 'Paid on %1$s @ %2$s', 'woocommerce' ),
			wc_format_datetime( $order->get_date_paid() ),
			wc_format_datetime( $order->get_date_paid(), get_option( 'time_format' ) )
		);
	}

	$response = [
		"order_id"       => $order_data->id,
		"created_at"     => $order_data->date_created->getTimestamp(),
		"status"         => $order_data->status,
		"line_items"     => $order_line_items,
		"payment_method" => $payment_method_string,
		"paid_on"        => $paid_on,
		"total"          => number_format( (float) $order_data->total, 2, '.', '' ),
	];

	if ( $is_admin ) {
		$remaining    = max( 0.0, (float) $order->get_remaining_refund_amount() );
		$refund_lines = [];
		foreach ( $order_items as $item_id => $item ) {
			$qty          = max( 1, (int) $item->get_quantity() );
			$qty_refunded = abs( (int) $order->get_qty_refunded_for_item( $item_id ) );
			$qty_left     = max( 0, $qty - $qty_refunded );
			$line_total   = (float) $item->get_total();
			$line_tax     = (float) $item->get_total_tax();
			$taxes_data   = $item->get_taxes();
			$taxes        = [];
			if ( ! empty( $taxes_data['total'] ) && is_array( $taxes_data['total'] ) ) {
				foreach ( $taxes_data['total'] as $tax_id => $tax_val ) {
					if ( (float) $tax_val > 0 ) {
						$taxes[] = [
							"id"    => (int) $tax_id,
							"total" => (float) $tax_val,
						];
					}
				}
			}
			$refund_lines[] = [
				"id"           => (int) $item_id,
				"name"         => $item->get_name(),
				"quantity"     => $qty,
				"qty_refunded" => $qty_refunded,
				"qty_left"     => $qty_left,
				"total"        => $line_total,
				"total_tax"    => $line_tax,
				"unit_total"   => ( $line_total + $line_tax ) / $qty,
				"taxes"        => $taxes,
			];
		}

		$gateway_out = null;
		$gateway     = function_exists( 'wc_get_payment_gateway_by_order' ) ? wc_get_payment_gateway_by_order( $order ) : false;
		if ( $gateway ) {
			try {
				$gw_title = (string) $gateway->get_title();
			} catch ( \Throwable $e ) {
				$gw_title = (string) ( $gateway->title ?? '' );
			}
			$can_gw = false;
			try {
				$can_gw = method_exists( $gateway, 'can_refund_order' )
					? (bool) $gateway->can_refund_order( $order )
					: (bool) $gateway->supports( 'refunds' );
			} catch ( \Throwable $e ) {
				$can_gw = false;
			}
			$gateway_out = [
				"id"         => $gateway->id,
				"title"      => $gw_title !== '' ? $gw_title : (string) $gateway->get_method_title(),
				"can_refund" => $can_gw,
			];
		}

		$response["refund_state"] = [
			"refundable"     => round( $remaining, 2 ),
			"order_total"    => (float) $order->get_total(),
			"total_refunded" => (float) $order->get_total_refunded(),
			"lines"          => $refund_lines,
			"refunds"        => $refund_records,
			"gateway"        => $gateway_out,
		];
	}

	return $response;
}

function captaincore_invoices_refund_create_func( WP_REST_Request $request ) {
	if ( ! function_exists( 'wc_get_order' ) || ! function_exists( 'wc_create_refund' ) ) {
		return new WP_Error( 'no_wc', 'WooCommerce is not available.', [ 'status' => 400 ] );
	}

	$order_id = (int) $request['id'];
	$order    = wc_get_order( $order_id );
	if ( ! $order || ! is_a( $order, 'WC_Order' ) || $order->get_status() === 'trash' ) {
		return new WP_Error( 'not_found', 'Invoice not found.', [ 'status' => 404 ] );
	}

	$remaining = max( 0.0, (float) $order->get_remaining_refund_amount() );
	$amount    = round( (float) $request->get_param( 'amount' ), 2 );
	if ( $amount <= 0 || $amount > $remaining + 0.001 ) {
		return new WP_Error(
			'invalid_amount',
			sprintf( 'Enter a refund amount between $0.01 and $%s.', number_format( $remaining, 2, '.', '' ) ),
			[ 'status' => 400 ]
		);
	}
	if ( $amount > $remaining ) {
		$amount = round( $remaining, 2 );
	}

	$reason        = sanitize_text_field( (string) ( $request->get_param( 'reason' ) ?? '' ) );
	$api_refund    = (bool) $request->get_param( 'api_refund' );
	$restock_param = $request->get_param( 'restock_items' );
	$restock_items = $restock_param === null ? true : (bool) $restock_param;

	if ( $api_refund ) {
		$gateway = function_exists( 'wc_get_payment_gateway_by_order' ) ? wc_get_payment_gateway_by_order( $order ) : false;
		$can_gw  = false;
		if ( $gateway ) {
			try {
				$can_gw = method_exists( $gateway, 'can_refund_order' )
					? (bool) $gateway->can_refund_order( $order )
					: (bool) $gateway->supports( 'refunds' );
			} catch ( \Throwable $e ) {
				$can_gw = false;
			}
		}
		if ( ! $can_gw ) {
			return new WP_Error( 'gateway_cannot_refund', 'This invoice’s payment gateway cannot process automatic refunds.', [ 'status' => 400 ] );
		}
	}

	$line_items     = [];
	$raw_line_items = $request->get_param( 'line_items' );
	if ( is_array( $raw_line_items ) && ! empty( $raw_line_items ) ) {
		$order_items = $order->get_items( apply_filters( 'woocommerce_purchase_order_item_types', 'line_item' ) );
		foreach ( $raw_line_items as $li ) {
			if ( ! is_array( $li ) || empty( $li['id'] ) ) {
				continue;
			}
			$item_id = (int) $li['id'];
			if ( ! isset( $order_items[ $item_id ] ) ) {
				continue;
			}
			$item     = $order_items[ $item_id ];
			$qty_max  = max( 0, (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $item_id ) ) );
			$qty      = max( 0, min( $qty_max, (int) ( $li['quantity'] ?? 0 ) ) );
			$ref_tot  = isset( $li['refund_total'] ) ? round( max( 0.0, (float) $li['refund_total'] ), 2 ) : 0.0;
			$ref_tax  = [];
			if ( ! empty( $li['refund_tax'] ) && is_array( $li['refund_tax'] ) ) {
				foreach ( $li['refund_tax'] as $t ) {
					if ( is_array( $t ) && isset( $t['id'], $t['refund_total'] ) && (float) $t['refund_total'] > 0 ) {
						$ref_tax[ (int) $t['id'] ] = round( (float) $t['refund_total'], 2 );
					}
				}
			}
			if ( $qty > 0 || $ref_tot > 0 || ! empty( $ref_tax ) ) {
				$line_items[ $item_id ] = [
					'qty'          => $qty,
					'refund_total' => $ref_tot,
					'refund_tax'   => $ref_tax,
				];
			}
		}
	}

	$refund = wc_create_refund( [
		'order_id'       => $order_id,
		'amount'         => $amount,
		'reason'         => $reason !== '' ? $reason : null,
		'line_items'     => $line_items,
		'refund_payment' => $api_refund,
		'restock_items'  => $restock_items,
	] );

	if ( is_wp_error( $refund ) ) {
		return new WP_Error( 'refund_failed', $refund->get_error_message(), [ 'status' => 400 ] );
	}
	if ( ! $refund ) {
		return new WP_Error( 'refund_failed', 'Could not create refund.', [ 'status' => 500 ] );
	}

	$desc = sprintf(
		'Refunded $%s%s%s',
		number_format( (float) $refund->get_amount(), 2, '.', '' ),
		$api_refund ? ' via gateway' : ' (manual record)',
		$reason !== '' ? " — {$reason}" : ''
	);
	CaptainCore\ActivityLog::log( 'refunded', 'invoice', $order_id, "Invoice #{$order_id}", $desc );
	if ( function_exists( 'wc_delete_shop_order_transients' ) ) {
		wc_delete_shop_order_transients( $order_id );
	}
	if ( class_exists( 'WC_Cache_Helper' ) ) {
		WC_Cache_Helper::invalidate_cache_group( 'orders' );
	}

	return [
		'success'   => true,
		'refund_id' => $refund->get_id(),
		'invoice'   => captaincore_invoices_get_func( $request ),
	];
}

function captaincore_invoices_refund_delete_func( WP_REST_Request $request ) {
	if ( ! function_exists( 'wc_get_order' ) ) {
		return new WP_Error( 'no_wc', 'WooCommerce is not available.', [ 'status' => 400 ] );
	}

	$order_id  = (int) $request['id'];
	$refund_id = (int) $request['refund_id'];
	$order     = wc_get_order( $order_id );
	if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
		return new WP_Error( 'not_found', 'Invoice not found.', [ 'status' => 404 ] );
	}

	$refund = wc_get_order( $refund_id );
	if ( ! $refund || ! is_a( $refund, 'WC_Order_Refund' ) || (int) $refund->get_parent_id() !== $order_id ) {
		return new WP_Error( 'refund_not_found', 'Refund record not found on this invoice.', [ 'status' => 404 ] );
	}

	$amount = (float) $refund->get_amount();
	$refund->delete( true );
	do_action( 'woocommerce_refund_deleted', $refund_id, $order_id );
	if ( function_exists( 'wc_delete_shop_order_transients' ) ) {
		wc_delete_shop_order_transients( $order_id );
	}
	if ( class_exists( 'WC_Cache_Helper' ) ) {
		WC_Cache_Helper::invalidate_cache_group( 'orders' );
	}

	CaptainCore\ActivityLog::log(
		'deleted',
		'invoice',
		$order_id,
		"Invoice #{$order_id}",
		sprintf( 'Deleted refund record #%d ($%s)', $refund_id, number_format( $amount, 2, '.', '' ) )
	);

	return [
		'success' => true,
		'invoice' => captaincore_invoices_get_func( $request ),
	];
}

function captaincore_invoices_pdf_func( WP_REST_Request $request ) {
	$value = $request['id'];
	$order = wc_get_order( $value );
	if ( ! $order ) {
		return new WP_Error( 'not_found', 'Invoice not found.', [ 'status' => 404 ] );
	}
	$user = new CaptainCore\User();
	if ( ! $user->is_admin() ) {
		// Ownership: the WooCommerce customer on the order, or a member of the
		// account it was billed to. The customer check leads — most orders
		// never received the captaincore_account_id meta, which 403'd rightful
		// owners on the meta-only check.
		$is_customer = (int) $order->get_customer_id() === get_current_user_id();
		$account_id  = $order->get_meta( 'captaincore_account_id' );
		if ( ! $is_customer && ( ! $account_id || ! $user->verify_accounts( [ $account_id ] ) ) ) {
			return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
		}
	}
	$order_data       = (object) $order->get_data();
	$order_items      = $order->get_items( apply_filters( 'woocommerce_purchase_order_item_types', 'line_item' ) );
	$order_line_items = "";
	foreach ( $order_items as $item_id => $item ) {
		$subtotal          = str_replace( "<bdi>", "", $order->get_formatted_line_subtotal( $item ) );
		$subtotal          = str_replace( "</bdi>", "", $subtotal );
		// Not every line item carries Details meta (addons often have none).
		$description       = $item->get_meta( 'Details' );
		$order_line_items .= "<tr><td width=\"536\">{$item->get_quantity()}x {$item->get_name()}<br /><small>{$description}</small></td><td>{$subtotal}</td></tr>";
	}

	$refunds = $order->get_refunds();
	foreach ( $refunds as $item ) {
		$description       = $item->get_post_title();
		$subtotal          = str_replace( "<bdi>", "", "-" . $item->get_formatted_refund_amount() );
		$subtotal          = str_replace( "</bdi>", "", $subtotal );
		$order_line_items .= "<tr><td width=\"536\">1x Refund<br /><small>{$description}</small></td><td>{$subtotal}</td></tr>";
		$order_data->total = $order_data->total - $item->get_amount();
	}

	$payment_method_title = $order->get_payment_method_title();
	if ( empty( $payment_method_title ) ) {
		$payment_gateways     = WC()->payment_gateways->payment_gateways();
		$payment_method       = $order->get_payment_method();
		$payment_method_title = isset( $payment_gateways[ $payment_method ] ) ? $payment_gateways[ $payment_method ]->get_title() : "Check";
	}
	$payment_method_string = sprintf(
		__( 'Payment via %s', 'woocommerce' ),
		esc_html( $payment_method_title )
	);

	$paid_on = '';
	if ( $order->get_date_paid() ) {
		$paid_on = sprintf(
			__( 'Paid on %1$s @ %2$s', 'woocommerce' ),
			wc_format_datetime( $order->get_date_paid() ),
			wc_format_datetime( $order->get_date_paid(), get_option( 'time_format' ) )
		);
	}

	$response = (object) [
		"order_id"       => $order_data->id,
		"created_at"     => $order_data->date_created->getTimestamp(),
		"status"         => $order_data->status,
		"line_items"     => $order_line_items,
		"payment_method" => $payment_method_string,
		"paid_on"        => $paid_on,
		"total"          => number_format( (float) $order_data->total, 2, '.', '' ),
	];

	$account_id        = $order->get_meta( 'captaincore_account_id' );
	$account           = ( new CaptainCore\Accounts )->get( $account_id );
	$customer_billing  = ( new CaptainCore\Account( $account_id ) )->get_billing();
	$customer_country  = WC()->countries->countries[ $customer_billing->country ] ?? '';
	$store_raw_country = get_option( 'woocommerce_default_country' );
	$split_country     = explode( ":", $store_raw_country );
	$store_country     = WC()->countries->countries[ $split_country[0] ];
	$store_state       = $split_country[1];
	$store_city        = get_option( 'woocommerce_store_city' );
	$store_postcode    = get_option( 'woocommerce_store_postcode' );
	$store_address     = get_option( 'blogname' ) . "<br />" .
						 get_option( 'woocommerce_store_address' ) . "<br/ >" .
						 get_option( 'woocommerce_store_address_2' ) . "<br />
						 $store_city, $store_state $store_postcode<br />
						 $store_country";
	$customer_address  = "<strong>{$account->name}</strong><br />";
	if ( ! empty( $customer_billing->first_name ) || ! empty( $customer_billing->last_name ) ) {
		$customer_address .= "{$customer_billing->first_name} {$customer_billing->last_name}<br>";
	}
	$customer_address .= "{$customer_billing->address_1}<br>";
	if ( ! empty( $customer_billing->address_2 ) ) {
		$customer_address .= "{$customer_billing->address_2}<br>";
	}
	$customer_address .= "{$customer_billing->city}, {$customer_billing->state} {$customer_billing->postcode}<br>
						  {$customer_country}";
	$created_at = $order_data->date_created->date( 'M jS Y' );
	$html2pdf   = new \Spipu\Html2Pdf\Html2Pdf( 'P', 'A4', 'en' );
	$html       = <<<HEREDOC
<style type="text/css">
p { font-size:16px; }
table { border-collapse: collapse; font-size:16px; }
img { margin-bottom: 1em; }
hr { height:1px;border-width:0;color: #59595b;background-color: #59595b; }
th, td { padding: 4px 16px; border-bottom: 1px solid #59595b; vertical-align: top; }
</style>
<page backtop="20px" backbottom="20px" backleft="20px" backright="20px">
<p><img width="155" src="https://anchor.host/wp-content/uploads/2015/01/logo.png" alt="Anchor Hosting"></p>
<hr />
<h2>Invoice #{$order_data->id}</h2>
<table cellspacing="0" style="width:100%;">
<tbody>
<tr>
   <td style="width:50%;">
   		{$store_address}
   </td>
   <td style="width:50%;">
		{$customer_address}
   </td>
</tr>
</tbody>
</table>
<p>Order was created on <strong>{$created_at}</strong> and is currently <strong>{$response->status} payment</strong>.</p>
<br /><br />
<table cellspacing="0">
<thead>
	<tr><th><span>Services</span></th><th><span>Amount</span></th></tr>
</thead>
<tbody>
	$order_line_items
	<tr><td style="text-align:right;">Total:</td><td>\${$response->total}</td></tr>
</tbody>
</table>
</page>
HEREDOC;
	$html2pdf->setTestTdInOnePage( false );
	$html2pdf->writeHTML( $html );

	header( 'Content-Type: application/pdf' );
	header( 'Content-Disposition: attachment; filename="invoice-' . $order_data->id . '.pdf"' );
	echo $html2pdf->output( '', 'S' );
	exit;
}

// The environment a hosting request is about: must run on one of our servers.
function captaincore_hosting_environment( $request ) {
	$site_id = (int) $request['id'];
	$env     = CaptainCore\Environments::for_site( $site_id, (string) ( $request['environment'] ?? 'Production' ) );
	if ( ! $env ) {
		return new WP_Error( 'not_found', 'Environment not found.', [ 'status' => 404 ] );
	}
	if ( (int) $env->server_id === 0 ) {
		return new WP_Error( 'not_own_server', 'This environment is not on one of our servers.', [ 'status' => 400 ] );
	}
	return $env;
}

function captaincore_site_hosting_response( $env ) {
	$server = CaptainCore\Servers::get( (int) $env->server_id );
	$last   = CaptainCore\HostConfigs::latest( $env->environment_id );
	$config = CaptainCore\HostConfigs::current( $env );
	$versions = [];
	foreach ( CaptainCore\HostConfigs::PHP_IMAGES as $v => $image ) {
		$versions[] = [ 'version' => $v, 'available' => $image !== '' ];
	}
	return [
		'environment_id' => (int) $env->environment_id,
		'container'      => (string) ( ( json_decode( (string) $env->details ) ?: new stdClass() )->container ?? '' ),
		'stack'          => CaptainCore\HostConfigs::stack( $env ),
		'config'         => CaptainCore\HostConfigs::for_browser( $config ),
		'revision'       => $last ? (int) $last->revision : 0,
		'status'         => $last ? $last->status : 'default',
		'result'         => $last && $last->result ? json_decode( $last->result ) : null,
		'applied_at'     => $last ? $last->applied_at : null,
		'history'        => CaptainCore\HostConfigs::history( $env->environment_id ),
		'server'         => $server ? [ 'server_id' => (int) $server->server_id, 'name' => $server->name, 'address' => $server->address, 'address_v6' => $server->address_v6 ] : null,
		'php_versions'   => $versions,
		'limits'         => CaptainCore\HostConfigs::LIMITS,
		'dns'            => CaptainCore\HostConfigs::dns_status( $config, $server ? $server->address : '' ),
	];
}

function captaincore_site_hosting_func( $request ) {
	$env = captaincore_hosting_environment( $request );
	return is_wp_error( $env ) ? $env : captaincore_site_hosting_response( $env );
}

// Saving makes a new revision and starts `host apply` right away.
function captaincore_site_hosting_update_func( $request ) {
	$env = captaincore_hosting_environment( $request );
	if ( is_wp_error( $env ) ) {
		return $env;
	}
	$params = $request->get_json_params();
	$row    = CaptainCore\HostConfigs::save( $env, $params['config'] ?? [], get_current_user_id(), $params['note'] ?? '', $params['agent'] ?? '' );
	if ( is_wp_error( $row ) ) {
		return $row;
	}
	return captaincore_site_hosting_response( $env ) + [ 'token' => CaptainCore\HostConfigs::apply( $env ) ];
}

function captaincore_site_hosting_action_func( $request ) {
	$env = captaincore_hosting_environment( $request );
	if ( is_wp_error( $env ) ) {
		return $env;
	}
	if ( $request['action'] === 'temporary-domain' ) {
		$params = $request->get_json_params();
		$host   = CaptainCore\HostConfigs::add_temporary_domain( $env, get_current_user_id(), ! empty( $params['primary'] ) );
		if ( is_wp_error( $host ) ) {
			return $host;
		}
	}
	if ( $request['action'] === 'restore' ) {
		$params = $request->get_json_params();
		$old    = CaptainCore\HostConfigs::revision( $env->environment_id, (int) ( $params['revision'] ?? 0 ) );
		if ( ! $old ) {
			return new WP_Error( 'not_found', 'Revision not found.', [ 'status' => 404 ] );
		}
		$row = CaptainCore\HostConfigs::save( $env, json_decode( $old->config, true ), get_current_user_id(), 'Restored revision ' . (int) $old->revision, $params['agent'] ?? '' );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
	}
	return captaincore_site_hosting_response( $env ) + [ 'token' => CaptainCore\HostConfigs::apply( $env ) ];
}

// Outgoing mail for one environment: the relay's sending domain and the
// container's recent messages from Mailgun (the relay tags each message with
// its container name).
function captaincore_site_hosting_mail_func( $request ) {
	$env = captaincore_hosting_environment( $request );
	if ( is_wp_error( $env ) ) {
		return $env;
	}
	$details   = json_decode( (string) $env->details ) ?: new stdClass();
	$container = (string) ( $details->container ?? '' );
	$domain    = CaptainCore\HostConfigs::mail_domain();
	$config    = CaptainCore\HostConfigs::current( $env );
	$out       = [ 'domain' => $domain, 'container' => $container, 'relay' => ( $config['mail'] ?? 'relay' ) !== 'off', 'events' => [], 'error' => '' ];
	if ( $domain === '' || $container === '' ) {
		return $out;
	}
	$res = CaptainCore\Remote\Mailgun::get( "v3/{$domain}/events", [ 'tags' => $container, 'limit' => 50, 'ascending' => 'no' ] );
	if ( ! empty( $res->errors ) ) {
		$out['error'] = 'Could not read Mailgun.';
		return $out;
	}
	foreach ( (array) ( $res->items ?? [] ) as $e ) {
		if ( ! in_array( $e->event ?? '', [ 'accepted', 'delivered', 'failed', 'rejected', 'complained' ], true ) ) {
			continue;
		}
		$headers = $e->message->headers ?? new stdClass();
		$out['events'][] = [
			'event'     => (string) $e->event,
			'severity'  => (string) ( $e->severity ?? '' ),
			'time'      => (int) ( $e->timestamp ?? 0 ),
			'to'        => (string) ( $e->recipient ?? '' ),
			'from'      => (string) ( $headers->from ?? ( $e->envelope->sender ?? '' ) ),
			'subject'   => (string) ( $headers->subject ?? '' ),
			'reason'    => (string) ( $e->{'delivery-status'}->description ?? ( $e->{'delivery-status'}->message ?? ( $e->reason ?? '' ) ) ),
			'test'      => ! empty( $e->flags->{'is-test-mode'} ),
		];
	}
	return $out;
}

// Page cache of one environment: how many pages are saved (GET), or delete
// them all (POST). Both ask the node through the CLI and answer at once.
function captaincore_site_hosting_cache_func( $request ) {
	$env = captaincore_hosting_environment( $request );
	if ( is_wp_error( $env ) ) {
		return $env;
	}
	$action = $request->get_method() === 'POST' ? 'clear' : 'status';
	$res    = CaptainCore\Run::execute( [ 'host', 'cache', $action, captaincore_hosting_target( $env ), '--json' ] );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$lines = array_filter( explode( "\n", trim( (string) ( $res['response'] ?? '' ) ) ) );
	$data  = json_decode( (string) end( $lines ) );
	if ( ! $data || ( $data->status ?? '' ) !== 'ok' ) {
		return new WP_Error( 'cache_unavailable', 'Could not reach the page cache: ' . ( $data->error ?? substr( (string) ( $res['response'] ?? '' ), 0, 200 ) ), [ 'status' => 502 ] );
	}
	if ( $action === 'clear' ) {
		$site = CaptainCore\Sites::get( (int) $env->site_id );
		CaptainCore\ProcessLog::insert( 'Cleared the page cache (' . (int) ( $data->cleared ?? 0 ) . ' saved pages)', (int) $env->site_id );
	}
	return [
		'enabled' => ! empty( $data->enabled ), 'pages' => (int) ( $data->pages ?? 0 ), 'bytes' => (int) ( $data->bytes ?? 0 ),
		'oldest'  => (int) ( $data->oldest ?? 0 ), 'newest' => (int) ( $data->newest ?? 0 ), 'now' => (int) ( $data->now ?? time() ),
		'cleared' => isset( $data->cleared ) ? (int) $data->cleared : null,
	];
}

// APM of one environment. GET: what visitors waited for over a range (1h,
// 24h, 7d), read from the node's hourly files through the CLI (`host apm`):
// requests from the access log always, and while the switch was on the
// WordPress side (transactions, plugins, queries, outside calls). POST
// { hours }: switch the recorder on for that long (0 = off). That is a new
// hosting revision, applied right away like any other save.
function captaincore_site_hosting_apm_func( $request ) {
	$env = captaincore_hosting_environment( $request );
	if ( is_wp_error( $env ) ) {
		return $env;
	}
	$plain  = CaptainCore\HostConfigs::stack( $env ) === 'plain';
	$config = CaptainCore\HostConfigs::current( $env );
	if ( $request->get_method() === 'POST' ) {
		// A plain site has requests to count but no WordPress to record.
		if ( $plain ) {
			return new WP_Error( 'plain_site', 'The WordPress recorder needs WordPress; this is a plain site.', [ 'status' => 400 ] );
		}
		$params = $request->get_json_params();
		$hours  = (int) ( $params['hours'] ?? 0 );
		if ( $hours !== 0 && ! in_array( $hours, CaptainCore\HostConfigs::APM_HOURS, true ) ) {
			return new WP_Error( 'invalid', 'APM can be on for 1, 4, 24 or 72 hours.', [ 'status' => 400 ] );
		}
		$apm            = CaptainCore\HostConfigs::sanitize_apm( $config['apm'] ?? null );
		$apm['enabled'] = $hours > 0;
		$apm['until']   = $hours > 0 ? time() + $hours * HOUR_IN_SECONDS : 0;
		$config['apm']  = $apm;
		$note           = $hours > 0 ? "APM on for {$hours} " . ( $hours === 1 ? 'hour' : 'hours' ) : 'APM off';
		$row            = CaptainCore\HostConfigs::save( $env, $config, get_current_user_id(), $note, $params['agent'] ?? '' );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		return [ 'apm' => CaptainCore\HostConfigs::sanitize_apm( $apm ), 'token' => CaptainCore\HostConfigs::apply( $env ) ];
	}
	$range = in_array( $request['range'], [ '1h', '24h', '7d' ], true ) ? $request['range'] : '1h';
	$res   = CaptainCore\Run::execute( [ 'host', 'apm', captaincore_hosting_target( $env ), '--range=' . $range, '--json' ] );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$lines = array_filter( explode( "\n", trim( (string) ( $res['response'] ?? '' ) ) ) );
	$data  = json_decode( (string) end( $lines ), true );
	if ( ! is_array( $data ) || ( $data['status'] ?? '' ) !== 'ok' ) {
		return new WP_Error( 'apm_unavailable', 'Could not read APM from the server: ' . ( $data['error'] ?? substr( (string) ( $res['response'] ?? '' ), 0, 200 ) ), [ 'status' => 502 ] );
	}
	$last = CaptainCore\HostConfigs::latest( $env->environment_id );
	unset( $data['status'] );
	$data['apm']     = CaptainCore\HostConfigs::sanitize_apm( $config['apm'] ?? null );
	$data['stack']   = $plain ? 'plain' : 'wordpress';
	$data['applied'] = $last ? $last->status : '';
	return $data;
}

// Remove an environment from its server. The caller types the site's name to
// confirm; the CLI takes a last local backup, parks the container (kept seven
// days) and reports back through /api host-site-removed.
function captaincore_site_hosting_remove_func( $request ) {
	$env = captaincore_hosting_environment( $request );
	if ( is_wp_error( $env ) ) {
		return $env;
	}
	$site    = CaptainCore\Sites::get( (int) $env->site_id );
	$confirm = strtolower( trim( (string) ( $request->get_json_params()['confirm'] ?? '' ) ) );
	if ( ! $site || ( $confirm !== strtolower( $site->name ) && $confirm !== strtolower( $site->site ) ) ) {
		return new WP_Error( 'confirm', 'Type the site name to confirm.', [ 'status' => 400 ] );
	}
	return [ 'token' => CaptainCore\Run::task( [ 'host', 'site', 'remove', captaincore_hosting_target( $env ) ] ) ];
}

// <site>[-env] for CLI commands about a hosting environment.
function captaincore_hosting_target( $env ) {
	$site = CaptainCore\Sites::get( (int) $env->site_id );
	return $site->site . ( strtolower( $env->environment ) === 'production' ? '' : '-' . strtolower( $env->environment ) );
}

// ── Site settings every host offers (customers and operators) ───────────────
// PHP version, clear cache and redirects for one environment, whichever host
// runs it: our servers (a hosting revision, then host apply / host cache) or
// Kinsta (the site's own API key). Gated by access to the site, not admin;
// everything else about our servers stays on the operator Hosting tab.
const CAPTAINCORE_KINSTA_PHP_VERSIONS = [ '8.2', '8.3', '8.4', '8.5' ];

// Kinsta runs a PHP switch, PHP restart or cache clear as an operation: it
// answers 202 with an operation id and does the work afterwards (a PHP switch
// can take minutes) and can still fail after accepting it ("Unexpected
// server-side errors", seen 2026-11-19). So the operation we started is kept
// per environment, checked with Kinsta on every settings read, and new
// requests are refused until it ends: the card shows Kinsta's real outcome,
// and a second change never piles onto one that is still running. The timeline entry is written when
// Kinsta says it finished, with whoever asked for it.
function captaincore_kinsta_op_key( $environment_id ) {
	return 'captaincore_kinsta_op_' . (int) $environment_id;
}

function captaincore_kinsta_op_labels( $op ) {
	// Bot protection changes carry their own (KinstaBots).
	if ( ! empty( $op['labels'] ) && is_array( $op['labels'] ) && count( $op['labels'] ) === 3 ) {
		return $op['labels'];
	}
	$env = $op['environment'] ?? 'Production';
	switch ( $op['kind'] ?? '' ) {
		case 'php':
			$v = $op['version'] ?? '';
			return [ "Switching PHP to {$v}", "Switched {$env} to PHP {$v} at Kinsta", "Kinsta could not switch {$env} to PHP {$v}" ];
		case 'restart':
			return [ 'Restarting PHP', "Restarted PHP on {$env} at Kinsta", "Kinsta could not restart PHP on {$env}" ];
		default:
			return [ 'Clearing the cache', "Cleared the Kinsta cache of {$env}", "Kinsta could not clear the cache of {$env}" ];
	}
}

function captaincore_kinsta_op_start( $site_id, $env, $kind, $operation_id, $extra = [] ) {
	$op = array_merge( [
		'kind'         => $kind,
		'operation_id' => (string) $operation_id,
		'site_id'      => (int) $site_id,
		'environment'  => $env->environment,
		'user_id'      => get_current_user_id(),
		'started_at'   => time(),
	], $extra );
	set_site_transient( captaincore_kinsta_op_key( $env->environment_id ), $op, 30 * MINUTE_IN_SECONDS );
	delete_site_transient( captaincore_kinsta_op_key( $env->environment_id ) . '_failed' );
	return $op;
}

// The environment's running operation after asking Kinsta, or null. A finished
// one is logged and cleared; a failed one leaves a message for ten minutes.
// A poll that fails keeps it pending; after 20 minutes it is given up.
function captaincore_kinsta_op_check( $env ) {
	$key = captaincore_kinsta_op_key( $env->environment_id );
	$op  = get_site_transient( $key );
	if ( ! is_array( $op ) || empty( $op['operation_id'] ) ) {
		return null;
	}
	$res    = CaptainCore\Providers\Kinsta::operation( (int) $op['site_id'], $op['operation_id'] );
	$status = (string) ( $res->status ?? '' );
	if ( $status === '202' || ( $status === '' && time() - (int) $op['started_at'] < 20 * MINUTE_IN_SECONDS ) ) {
		return $op;
	}
	delete_site_transient( $key );
	[ , $done, $failed ] = captaincore_kinsta_op_labels( $op );
	$log = ! isset( $op['log'] ) || $op['log'];
	if ( $status === '200' ) {
		if ( $log ) {
			CaptainCore\ProcessLog::insert( $done, (int) $op['site_id'], 1, (int) $op['user_id'] );
		}
		return null;
	}
	// A failed operation says "Operation failed! Please refer to `data`…"; the reason is in data.message.
	$why = $status === '' ? 'Kinsta did not report back in 20 minutes.' : trim( (string) ( $res->data->message ?? $res->message ?? '' ) );
	if ( $log ) {
		CaptainCore\ProcessLog::insert( $failed . ( $why !== '' ? ": {$why}" : '' ), (int) $op['site_id'], 1, (int) $op['user_id'] );
	}
	set_site_transient( $key . '_failed', $failed . '. Nothing changed.' . ( $why !== '' ? " Kinsta said: {$why}" : '' ), 10 * MINUTE_IN_SECONDS );
	return null;
}

// Refuse a new Kinsta request while one is still running on the environment.
function captaincore_kinsta_op_busy( $env ) {
	$op = captaincore_kinsta_op_check( $env );
	if ( ! $op ) {
		return null;
	}
	[ $label ] = captaincore_kinsta_op_labels( $op );
	return new WP_Error( 'kinsta_busy', "Kinsta is still working on {$env->environment} ({$label}). Try again when it finishes.", [ 'status' => 409 ] );
}

function captaincore_site_settings_target( $request ) {
	$site_id = (int) $request['id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}
	$site = CaptainCore\Sites::get( $site_id );
	$env  = $site ? CaptainCore\Environments::for_site( $site_id, (string) $request['environment'] ) : null;
	if ( ! $env ) {
		return new WP_Error( 'not_found', 'Environment not found.', [ 'status' => 404 ] );
	}
	$host = CaptainCore\Environments::host( $env, $site );
	if ( $host === 'captaincore' && (int) $env->server_id > 0 ) {
		$host = 'captaincore';
	} elseif ( $host === 'kinsta' && ! empty( $site->provider_site_id ) ) {
		$host = 'kinsta';
	} else {
		return new WP_Error( 'not_supported', 'These settings are not available for this host.', [ 'status' => 400 ] );
	}
	return [ 'site' => $site, 'env' => $env, 'host' => $host ];
}

// What the environment runs now on our servers: the latest revision, or when
// that one failed to apply (the node puts the site back), the newest revision
// that did apply. Saves build on this so a failed change is not retried.
function captaincore_site_settings_base( $env ) {
	$last = CaptainCore\HostConfigs::latest( $env->environment_id );
	if ( ! $last || $last->status !== 'failed' ) {
		return [ CaptainCore\HostConfigs::current( $env ), '' ];
	}
	global $wpdb;
	$row    = $wpdb->get_row( $wpdb->prepare(
		"SELECT config FROM {$wpdb->base_prefix}captaincore_host_configs WHERE environment_id = %d AND status = 'applied' ORDER BY revision DESC LIMIT 1",
		(int) $env->environment_id ) );
	$config = $row ? json_decode( $row->config, true ) : CaptainCore\HostConfigs::default_for( $env );
	$result = json_decode( (string) $last->result );
	$why    = (string) ( $result->error ?? '' );
	$note   = $last->note !== '' ? $last->note : 'The last change';
	return [ $config, "{$note} did not apply, so nothing changed." . ( $why !== '' ? " The server said: {$why}" : '' ) ];
}

function captaincore_site_settings_response( $t, $op = false ) {
	if ( $t['host'] === 'captaincore' ) {
		[ $config, $failed ] = captaincore_site_settings_base( $t['env'] );
		$last    = CaptainCore\HostConfigs::latest( $t['env']->environment_id );
		$plain   = CaptainCore\HostConfigs::stack( $t['env'] ) === 'plain';
		return [
			'host'      => 'captaincore',
			'php'       => [ 'version' => (string) ( $config['php']['version'] ?? '' ), 'versions' => array_keys( array_filter( CaptainCore\HostConfigs::PHP_IMAGES ) ) ],
			'cache'     => ! $plain && ! empty( $config['page_cache']['enabled'] ),
			'redirects' => array_values( (array) ( $config['redirects'] ?? [] ) ),
			'applying'  => $last && $last->status === 'pending',
			'error'     => $failed,
		];
	}
	// The PHP version is only read once no operation is running, so the
	// card keeps the old version until Kinsta has finished the switch.
	if ( $op === false ) {
		$op = captaincore_kinsta_op_check( $t['env'] );
	}
	$version  = CaptainCore\Providers\Kinsta::php_version( (int) $t['site']->site_id, $t['env']->environment );
	$versions = CAPTAINCORE_KINSTA_PHP_VERSIONS;
	if ( is_string( $version ) && $version !== '' && ! in_array( $version, $versions, true ) ) {
		array_unshift( $versions, $version );
	}
	$failed = get_site_transient( captaincore_kinsta_op_key( $t['env']->environment_id ) . '_failed' );
	return [
		'host'      => 'kinsta',
		'php'       => [ 'version' => is_string( $version ) ? $version : '', 'versions' => $versions ],
		'cache'     => true,
		'redirects' => null,
		'applying'  => (bool) $op,
		'pending'   => $op ? [
			'kind'       => $op['kind'],
			'label'      => captaincore_kinsta_op_labels( $op )[0],
			'version'    => (string) ( $op['version'] ?? '' ),
			'started_at' => (int) $op['started_at'],
		] : null,
		'error'     => is_wp_error( $version ) ? 'Could not read the PHP version from Kinsta.' : ( is_string( $failed ) ? $failed : '' ),
	];
}

function captaincore_site_settings_func( $request ) {
	$t = captaincore_site_settings_target( $request );
	return is_wp_error( $t ) ? $t : captaincore_site_settings_response( $t );
}

// Body: { php_version } or { redirects: [ {from, to, code} ] } (our servers only).
function captaincore_site_settings_update_func( $request ) {
	$t = captaincore_site_settings_target( $request );
	if ( is_wp_error( $t ) ) {
		return $t;
	}
	$params  = (array) $request->get_json_params();
	$site_id = (int) $t['site']->site_id;
	$label   = $t['env']->environment;
	if ( isset( $params['php_version'] ) ) {
		$version = (string) $params['php_version'];
		if ( $t['host'] === 'kinsta' ) {
			if ( ! in_array( $version, CAPTAINCORE_KINSTA_PHP_VERSIONS, true ) ) {
				return new WP_Error( 'invalid', "PHP {$version} is not offered.", [ 'status' => 400 ] );
			}
			if ( $busy = captaincore_kinsta_op_busy( $t['env'] ) ) {
				return $busy;
			}
			$res = CaptainCore\Providers\Kinsta::set_php_version( $site_id, $label, $version );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$op = captaincore_kinsta_op_start( $site_id, $t['env'], 'php', $res->operation_id, [ 'version' => $version ] );
			return captaincore_site_settings_response( $t, $op );
		}
		[ $config ] = captaincore_site_settings_base( $t['env'] );
		$config['php']['version'] = $version;
		$note = "PHP {$version}";
	} elseif ( isset( $params['redirects'] ) && $t['host'] === 'captaincore' ) {
		[ $config ]          = captaincore_site_settings_base( $t['env'] );
		$config['redirects'] = array_values( (array) $params['redirects'] );
		$note                = 'Redirects (' . count( $config['redirects'] ) . ')';
	} else {
		return new WP_Error( 'invalid', 'Nothing to change.', [ 'status' => 400 ] );
	}
	$row = CaptainCore\HostConfigs::save( $t['env'], $config, get_current_user_id(), $note . ', from site settings' );
	if ( is_wp_error( $row ) ) {
		return $row;
	}
	CaptainCore\ProcessLog::insert( "Started a change to {$label} on our servers: {$note}", $site_id );
	return captaincore_site_settings_response( $t ) + [ 'token' => CaptainCore\HostConfigs::apply( $t['env'] ) ];
}

// Restart PHP: Kinsta's PHP engine through its API, or FrankenPHP in the
// environment's container on our servers (a few seconds, then its health).
function captaincore_site_restart_php_func( $request ) {
	$t = captaincore_site_settings_target( $request );
	if ( is_wp_error( $t ) ) {
		return $t;
	}
	$site_id = (int) $t['site']->site_id;
	$label   = $t['env']->environment;
	if ( $t['host'] === 'kinsta' ) {
		if ( $busy = captaincore_kinsta_op_busy( $t['env'] ) ) {
			return $busy;
		}
		$res = CaptainCore\Providers\Kinsta::restart_php( $site_id, $label );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$op = captaincore_kinsta_op_start( $site_id, $t['env'], 'restart', $res->operation_id );
		return [ 'host' => 'kinsta', 'health' => '', 'settings' => captaincore_site_settings_response( $t, $op ) ];
	}
	$details   = json_decode( (string) $t['env']->details ) ?: new stdClass();
	$container = (string) ( $details->container ?? '' );
	if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,62}$/', $container ) ) {
		return new WP_Error( 'no_container', 'This environment has no container yet.', [ 'status' => 409 ] );
	}
	$res = CaptainCore\Run::execute( [ 'node', 'restart', (string) (int) $t['env']->server_id, $container, 'php' ] );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$lines = array_filter( explode( "\n", trim( (string) ( $res['response'] ?? '' ) ) ) );
	$data  = json_decode( (string) end( $lines ) );
	if ( ! $data || ( $data->status ?? '' ) !== 'ok' ) {
		return new WP_Error( 'restart_failed', 'PHP did not restart. Try again in a minute, or ask us to look.', [ 'status' => 502 ] );
	}
	CaptainCore\ProcessLog::insert( "Restarted PHP on {$label}", $site_id );
	return [ 'host' => 'captaincore', 'health' => (string) ( $data->health ?? '' ) ];
}

function captaincore_site_cache_clear_func( $request ) {
	$t = captaincore_site_settings_target( $request );
	if ( is_wp_error( $t ) ) {
		return $t;
	}
	$site_id = (int) $t['site']->site_id;
	if ( $t['host'] === 'kinsta' ) {
		if ( $busy = captaincore_kinsta_op_busy( $t['env'] ) ) {
			return $busy;
		}
		$res = CaptainCore\Providers\Kinsta::clear_cache( $site_id, $t['env']->environment );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$op = captaincore_kinsta_op_start( $site_id, $t['env'], 'cache', $res->operation_id );
		return [ 'cleared' => null, 'host' => 'kinsta', 'settings' => captaincore_site_settings_response( $t, $op ) ];
	}
	$res = CaptainCore\Run::execute( [ 'host', 'cache', 'clear', captaincore_hosting_target( $t['env'] ), '--json' ] );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$lines = array_filter( explode( "\n", trim( (string) ( $res['response'] ?? '' ) ) ) );
	$data  = json_decode( (string) end( $lines ) );
	if ( ! $data || ( $data->status ?? '' ) !== 'ok' ) {
		return new WP_Error( 'cache_unavailable', 'Could not reach the page cache.', [ 'status' => 502 ] );
	}
	CaptainCore\ProcessLog::insert( 'Cleared the page cache of ' . $t['env']->environment . ' (' . (int) ( $data->cleared ?? 0 ) . ' saved pages)', $site_id );
	return [ 'cleared' => (int) ( $data->cleared ?? 0 ), 'host' => 'captaincore' ];
}

// Local backups (ZFS snapshots) on the node: listed live through the CLI.
function captaincore_site_hosting_backups_func( $request ) {
	$env = captaincore_hosting_environment( $request );
	if ( is_wp_error( $env ) ) {
		return $env;
	}
	$res = CaptainCore\Run::execute( [ 'host', 'backup', 'list', captaincore_hosting_target( $env ), '--json' ] );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$lines = array_filter( explode( "\n", trim( (string) ( $res['response'] ?? '' ) ) ) );
	$data  = json_decode( (string) end( $lines ) );
	if ( ! $data || ( $data->status ?? '' ) !== 'ok' ) {
		return new WP_Error( 'backups_unavailable', 'Could not list local backups: ' . ( $data->error ?? substr( (string) ( $res['response'] ?? '' ), 0, 200 ) ), [ 'status' => 502 ] );
	}
	return [ 'backups' => $data->backups ];
}

// create | restore | delete → a CLI job token the dashboard streams.
function captaincore_site_hosting_backups_action_func( $request ) {
	$env = captaincore_hosting_environment( $request );
	if ( is_wp_error( $env ) ) {
		return $env;
	}
	$params = $request->get_json_params();
	$action = (string) ( $params['action'] ?? '' );
	$name   = (string) ( $params['backup'] ?? '' );
	$what   = (string) ( $params['what'] ?? 'both' );
	$target = captaincore_hosting_target( $env );
	if ( $action === 'create' ) {
		$argv = [ 'host', 'backup', 'create', $target ];
	} elseif ( in_array( $action, [ 'restore', 'delete' ], true ) && preg_match( '/^cc-\d{8}T\d{6}-(daily|manual|pre-restore|pre-deploy)$/', $name ) ) {
		$argv = [ 'host', 'backup', $action, $target, $name ];
		if ( $action === 'restore' ) {
			if ( ! in_array( $what, [ 'both', 'files', 'database' ], true ) ) {
				return new WP_Error( 'invalid', 'Restore files, database or both.', [ 'status' => 400 ] );
			}
			$argv[] = '--what=' . $what;
		}
	} else {
		return new WP_Error( 'invalid', 'Unknown backup action.', [ 'status' => 400 ] );
	}
	CaptainCore\ProcessLog::insert( ucfirst( $action ) . ' local backup' . ( $name ? " {$name}" : '' ) . ( $action === 'restore' ? " ({$what})" : '' ), (int) $env->site_id );
	return [ 'token' => CaptainCore\Run::task( $argv ) ];
}

// How one environment of a site is copied onto another, by who hosts each:
// both on the same one of our servers → the node copies (host deploy, files
// and/or database); onto one of ours from anywhere else → the source's
// latest backup replaces it (host refresh); both at the site's provider →
// the provider's own push (the browser calls /sites/environments/push).
// From ours to a provider is not possible yet.
function captaincore_environment_deploy_plan( $site, $from_env, $to_env ) {
	// A plain site (HTML files, no WordPress) has nothing to copy, and a copy
	// onto one would replace its pages with WordPress.
	foreach ( [ $from_env, $to_env ] as $e ) {
		if ( CaptainCore\HostConfigs::stack( $e ) === 'plain' ) {
			return 'plain';
		}
	}
	$fh = CaptainCore\Environments::host( $from_env, $site );
	$th = CaptainCore\Environments::host( $to_env, $site );
	if ( $th === 'captaincore' ) {
		if ( $fh === 'captaincore' && (int) $from_env->server_id === (int) $to_env->server_id ) {
			return 'node';
		}
		return 'backup';
	}
	if ( $fh === $th && $th === $site->provider && $fh !== 'captaincore' ) {
		return 'provider';
	}
	return '';
}

function captaincore_site_environments_deploy_func( $request ) {
	$site = CaptainCore\Sites::get( (int) $request['id'] );
	if ( ! $site ) {
		return new WP_Error( 'not_found', 'Site not found.', [ 'status' => 404 ] );
	}
	$params   = $request->get_json_params();
	$from_env = CaptainCore\Environments::for_site( $site->site_id, (string) ( $params['from'] ?? '' ) );
	$to_env   = CaptainCore\Environments::for_site( $site->site_id, (string) ( $params['to'] ?? '' ) );
	$what     = (string) ( $params['what'] ?? 'both' );
	if ( ! $from_env || ! $to_env || (int) $from_env->environment_id === (int) $to_env->environment_id
		|| ! CaptainCore\Environments::valid_name( $from_env->environment ) || ! CaptainCore\Environments::valid_name( $to_env->environment ) ) {
		return new WP_Error( 'invalid', 'Pick two different environments of this site.', [ 'status' => 400 ] );
	}
	if ( ! in_array( $what, [ 'both', 'files', 'database' ], true ) ) {
		return new WP_Error( 'invalid', 'Deploy files, database or both.', [ 'status' => 400 ] );
	}
	$plan = captaincore_environment_deploy_plan( $site, $from_env, $to_env );
	$from = strtolower( $from_env->environment );
	$to   = strtolower( $to_env->environment );
	if ( $plan === 'node' ) {
		CaptainCore\ProcessLog::insert( "Deploy {$from} to {$to} ({$what})", (int) $site->site_id );
		return [ 'method' => 'node', 'token' => CaptainCore\Run::task( [ 'host', 'deploy', $site->site, '--from=' . $from, '--to=' . $to, '--what=' . $what ] ) ];
	}
	if ( $plan === 'backup' ) {
		if ( $what !== 'both' ) {
			return new WP_Error( 'invalid', 'Copying across hosts replaces files and database together.', [ 'status' => 400 ] );
		}
		$target = $site->site . ( $to === 'production' ? '' : '-' . $to );
		CaptainCore\ProcessLog::insert( "Refresh {$to} from {$from}'s latest backup", (int) $site->site_id );
		return [ 'method' => 'backup', 'token' => CaptainCore\Run::task( [ 'host', 'refresh', $target, '--from=' . $from ] ) ];
	}
	if ( $plan === 'plain' ) {
		return new WP_Error( 'plain', 'A plain site (HTML files, no WordPress) cannot be deployed to or from. Upload its files over SFTP instead.', [ 'status' => 400 ] );
	}
	if ( $plan === 'provider' ) {
		return [ 'method' => 'provider', 'source_environment_id' => (int) $from_env->environment_id, 'target_environment_id' => (int) $to_env->environment_id ];
	}
	return new WP_Error( 'unsupported', "Copying {$from_env->environment} (on our servers) to {$to_env->environment} at " . ucfirst( (string) $site->provider ) . ' is not possible yet.', [ 'status' => 400 ] );
}

// Staging on our own servers: create it, or deploy between the two
// environments. Both return a CLI job token the dashboard streams.
function captaincore_site_hosting_deploy_func( $request ) {
	$site = CaptainCore\Sites::get( (int) $request['id'] );
	if ( ! $site ) {
		return new WP_Error( 'not_found', 'Site not found.', [ 'status' => 404 ] );
	}
	$params = $request->get_json_params();
	if ( $request['action'] === 'staging' ) {
		CaptainCore\ProcessLog::insert( 'Create staging from production', (int) $site->site_id );
		return [ 'token' => CaptainCore\Run::task( [ 'host', 'staging', 'create', $site->site ] ) ];
	}
	$to   = strtolower( (string) ( $params['to'] ?? '' ) );
	$what = (string) ( $params['what'] ?? 'both' );
	if ( ! in_array( $to, [ 'staging', 'production' ], true ) || ! in_array( $what, [ 'both', 'files', 'database' ], true ) ) {
		return new WP_Error( 'invalid', 'Deploy to staging or production; files, database or both.', [ 'status' => 400 ] );
	}
	$from = $to === 'staging' ? 'production' : 'staging';
	CaptainCore\ProcessLog::insert( "Deploy {$from} to {$to} ({$what})", (int) $site->site_id );
	return [ 'token' => CaptainCore\Run::task( [ 'host', 'deploy', $site->site, '--to=' . $to, '--what=' . $what ] ) ];
}

function captaincore_public_keys_response() {
	$keys = [];
	foreach ( CaptainCore\PublicKeys::team() as $key ) {
		$user   = get_userdata( (int) $key->user_id );
		$keys[] = [
			'public_key_id' => (int) $key->public_key_id,
			'title'         => $key->title,
			'key_type'      => $key->key_type,
			'fingerprint'   => $key->fingerprint,
			'added_by'      => $user ? $user->display_name : '',
			'created_at'    => $key->created_at,
		];
	}
	return [ 'keys' => $keys, 'environments' => CaptainCore\PublicKeys::deploy_status() ];
}

function captaincore_public_keys_func( $request ) {
	return captaincore_public_keys_response();
}

// Saving or removing a key redeploys every site on our servers right away;
// the job token comes back so the UI can follow it.
function captaincore_public_keys_create_func( $request ) {
	$params = $request->get_json_params();
	$key    = CaptainCore\PublicKeys::add( $params['title'] ?? '', $params['public_key'] ?? '', get_current_user_id() );
	if ( is_wp_error( $key ) ) {
		return $key;
	}
	return captaincore_public_keys_response() + [ 'token' => CaptainCore\PublicKeys::deploy_all() ];
}

function captaincore_public_keys_delete_func( $request ) {
	$id  = (int) $request['id'];
	$key = CaptainCore\PublicKeys::get( $id );
	if ( ! $key || ( $key->kind ?? 'team' ) === 'personal' ) { // personal keys belong to their owner (Profile)
		return new WP_Error( 'not_found', 'Key not found.', [ 'status' => 404 ] );
	}
	CaptainCore\PublicKeys::delete( $id );
	return captaincore_public_keys_response() + [ 'token' => CaptainCore\PublicKeys::deploy_all() ];
}

function captaincore_public_keys_deploy_func( $request ) {
	return [ 'token' => CaptainCore\PublicKeys::deploy_all() ];
}

// ── Your own SSH keys (Profile) ────────────────────────────────────────────
// Anyone signed in keeps their own public keys here. They reach every
// environment on our servers whose site that person can access, and follow
// access as it changes. Kinsta sites take keys through MyKinsta, not these.
function captaincore_my_ssh_keys_response( $user_id ) {
	$keys = array_map( function ( $k ) {
		return [ 'id' => (int) $k->public_key_id, 'title' => $k->title, 'key_type' => $k->key_type, 'fingerprint' => $k->fingerprint, 'created_at' => $k->created_at ];
	}, CaptainCore\PublicKeys::for_user( $user_id ) );
	return [ 'keys' => $keys, 'reach' => CaptainCore\PublicKeys::user_reach_count( $user_id ), 'reach_kinsta' => CaptainCore\PublicKeys::user_kinsta_reach_count( $user_id ), 'max' => CaptainCore\PublicKeys::PERSONAL_MAX ];
}

function captaincore_my_ssh_keys_func( $request ) {
	return captaincore_my_ssh_keys_response( get_current_user_id() );
}

function captaincore_my_ssh_keys_create_func( $request ) {
	$params = (array) $request->get_json_params();
	$key    = CaptainCore\PublicKeys::add( $params['title'] ?? '', $params['public_key'] ?? '', get_current_user_id(), 'personal' );
	if ( is_wp_error( $key ) ) {
		return $key;
	}
	return captaincore_my_ssh_keys_response( get_current_user_id() ) + [ 'token' => CaptainCore\PublicKeys::deploy_stale() ];
}

function captaincore_my_ssh_keys_delete_func( $request ) {
	$key = CaptainCore\PublicKeys::get( (int) $request['id'] );
	if ( ! $key || ( $key->kind ?? '' ) !== 'personal' || (int) $key->user_id !== get_current_user_id() ) {
		return new WP_Error( 'not_found', 'Key not found.', [ 'status' => 404 ] );
	}
	CaptainCore\PublicKeys::delete( (int) $key->public_key_id );
	return captaincore_my_ssh_keys_response( get_current_user_id() ) + [ 'token' => CaptainCore\PublicKeys::deploy_stale() ];
}

function captaincore_servers_func( $request ) {
	return CaptainCore\Servers::list_all();
}

// Live metrics from the node (CLI `node stats`). Also stores a health summary
// on the server row (details), which the Servers card shows.
function captaincore_servers_stats_func( $request ) {
	$id     = (int) $request['id'];
	$server = CaptainCore\Servers::get( $id );
	if ( ! $server ) {
		return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	$range = in_array( $request['range'], [ '1h', '24h', '7d' ], true ) ? $request['range'] : '1h';
	$res   = CaptainCore\Run::execute( [ 'node', 'stats', (string) $id, '--range=' . $range ] );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$lines = array_filter( explode( "\n", trim( (string) ( $res['response'] ?? '' ) ) ) );
	$data  = json_decode( (string) end( $lines ) );
	if ( ! $data || ( $data->status ?? '' ) !== 'ok' ) {
		return new WP_Error( 'stats_unavailable', 'Could not read the server: ' . substr( (string) ( $res['response'] ?? '' ), 0, 300 ), [ 'status' => 502 ] );
	}
	$sys     = $data->system;
	$details = json_decode( (string) $server->details ) ?: new stdClass();
	$details->last_seen       = current_time( 'mysql' );
	$details->os              = $sys->os ?? '';
	$details->kernel          = $sys->kernel ?? '';
	$details->uptime_s        = (int) ( $sys->uptime_s ?? 0 );
	$details->pool_health     = $sys->pool->health ?? '';
	$details->pool_cap        = $sys->pool->cap ?? '';
	$details->updates_pending = (int) ( $sys->updates_pending ?? 0 );
	$details->reboot_required = ! empty( $sys->reboot_required );
	$details->cpu             = $data->now->cpu ?? null;
	CaptainCore\Servers::update( [ 'details' => wp_json_encode( $details ) ], [ 'server_id' => $id ] );
	// Name each container's site, so the page can link to it.
	global $wpdb;
	$sites = [];
	foreach ( $wpdb->get_results( $wpdb->prepare(
		"SELECT e.details, e.environment, s.site_id, s.name FROM {$wpdb->base_prefix}captaincore_environments e
		 JOIN {$wpdb->base_prefix}captaincore_sites s ON s.site_id = e.site_id WHERE e.server_id = %d", $id ) ) as $row ) {
		$d = json_decode( (string) $row->details );
		if ( ! empty( $d->container ) ) {
			$sites[ $d->container ] = [ 'site_id' => (int) $row->site_id, 'name' => $row->name, 'environment' => $row->environment ];
		}
	}
	foreach ( $data->containers as $c ) {
		$c->site = $sites[ $c->name ] ?? null;
	}
	unset( $data->status );
	$data->server = CaptainCore\Servers::present( CaptainCore\Servers::get( $id ) );
	return $data;
}

// Servers → Add site…: creates the site, then the CLI builds its container
// (`host site create`) as a job the dashboard streams.
function captaincore_servers_add_site_func( $request ) {
	$server = CaptainCore\Servers::get( (int) $request['id'] );
	if ( ! $server ) {
		return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	$params  = $request->get_json_params();
	$start   = in_array( $params['start'] ?? '', [ 'empty', 'plain' ], true ) ? $params['start'] : 'wordpress';
	$created = CaptainCore\HostConfigs::create_site( $server, $params['name'] ?? '', $start, get_current_user_id(), (int) ( $params['account_id'] ?? 0 ) );
	if ( is_wp_error( $created ) ) {
		return $created;
	}
	CaptainCore\ProcessLog::insert( 'Created on ' . $server->name, $created['site_id'] );
	return $created + [ 'token' => CaptainCore\Run::task( [ 'host', 'site', 'create', (string) $created['site_id'] ] ) ];
}

// New site dialog → Our servers: where a site can go (Servers::placement)
// and the temporary domain zone the dialog previews.
function captaincore_servers_locations_func( $request ) {
	$zone = CaptainCore\HostConfigs::temporary_zone();
	return [ 'locations' => CaptainCore\Servers::placement(), 'zone' => $zone ? $zone->name : '' ];
}

// New site dialog → Our servers: a fresh site at a location, on the server
// with the most room there (or the one the operator picked), with the same
// accounts the Kinsta path sets up and the notes email. The job it returns
// builds the container (`host site create`).
function captaincore_servers_place_site_func( $request ) {
	$p      = (array) $request->get_json_params();
	$server = CaptainCore\Servers::pick( (string) ( $p['location'] ?? '' ), (int) ( $p['server_id'] ?? 0 ) );
	if ( is_wp_error( $server ) ) {
		return $server;
	}
	$domain = strtolower( trim( (string) ( $p['domain'] ?? '' ) ) );
	$domain = preg_replace( '~[/?#].*$~', '', preg_replace( '~^[a-z]+://~', '', $domain ) );
	if ( $domain !== '' && ! preg_match( '/^(?=.{3,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain ) ) {
		$domain = '';
	}
	$ids = function ( $v ) {
		return array_values( array_filter( array_map( 'intval', (array) $v ), function ( $id ) { return $id > 0 && CaptainCore\Accounts::get( $id ); } ) );
	};
	$customer = $ids( [ $p['customer_id'] ?? 0 ] );
	$billing  = $ids( [ $p['account_id'] ?? 0 ] );
	$start    = in_array( $p['start'] ?? '', [ 'plain' ], true ) ? 'plain' : 'wordpress';
	$owners   = [ 'name' => $domain, 'customer_id' => $customer[0] ?? 0, 'shared_with' => $ids( $p['shared_with'] ?? [] ) ];
	// Copy an existing site: a new site from its latest production backup.
	$copy     = (int) ( $p['copy_site_id'] ?? 0 );
	$created  = $copy
		? CaptainCore\HostConfigs::restore_to_new_site( $server, $copy, 'Production', 'latest', (string) ( $p['name'] ?? '' ), get_current_user_id(), false, $billing[0] ?? 0, $owners )
		: CaptainCore\HostConfigs::create_site( $server, (string) ( $p['name'] ?? '' ), $start, get_current_user_id(), $billing[0] ?? 0, null, $owners );
	if ( is_wp_error( $created ) ) {
		return $created;
	}
	if ( ! $copy ) {
		CaptainCore\ProcessLog::insert( 'Created on ' . $server->name, $created['site_id'] );
	}
	$site  = CaptainCore\Sites::get( $created['site_id'] );
	$src   = $copy ? CaptainCore\Sites::get( $copy ) : null;
	$notes = trim( substr( (string) ( $p['notes'] ?? '' ), 0, 2000 ) );
	if ( $notes !== '' ) {
		$account = $site && $site->customer_id ? CaptainCore\Accounts::get( (int) $site->customer_id ) : null;
		CaptainCore\Mailer::send_new_site_notes( [ 'name' => $created['site'], 'domain' => $domain ?: $created['domain'], 'datacenter' => $server->name . ' (' . $server->location . ')', 'clone' => $src ? $src->name : '' ],
			$notes, $account->name ?? '', (object) ( new CaptainCore\User )->fetch() );
	}
	return $created + [
		'server' => $server->name, 'location' => $server->location,
		'customer_id' => $site ? (int) $site->customer_id : 0,
		'token' => CaptainCore\Run::task( [ 'host', 'site', 'create', (string) $created['site_id'] ] ),
	];
}

// Add environment → on one of our servers: a new environment of this site
// (any provider) built from a backup of one of its environments
// (HostConfigs::add_environment), by the `host site create` job this returns.
function captaincore_site_environment_on_server_func( $request ) {
	$params = $request->get_json_params();
	$server = CaptainCore\Servers::get( (int) ( $params['server_id'] ?? 0 ) );
	if ( ! $server ) {
		return new WP_Error( 'not_found', 'Pick one of our servers.', [ 'status' => 404 ] );
	}
	$created = CaptainCore\HostConfigs::add_environment( (int) $request['id'], $server, (string) ( $params['name'] ?? '' ), get_current_user_id(),
		(string) ( $params['from'] ?? 'Production' ), (string) ( $params['backup_id'] ?? 'latest' ), ! empty( $params['cron'] ) );
	if ( is_wp_error( $created ) ) {
		return $created;
	}
	return $created + [ 'token' => CaptainCore\Run::task( [ 'host', 'site', 'create', (string) $created['site_id'], '--environment=' . $created['environment'] ] ) ];
}

// Backups → Restore to a new site: any site's long-term backup becomes a new
// site on one of our servers (HostConfigs::restore_to_new_site), built by the
// `host site create` job this returns.
function captaincore_backup_restore_to_server_func( $request ) {
	$params = $request->get_json_params();
	$server = CaptainCore\Servers::get( (int) ( $params['server_id'] ?? 0 ) );
	if ( ! $server ) {
		return new WP_Error( 'not_found', 'Pick one of our servers.', [ 'status' => 404 ] );
	}
	$created = CaptainCore\HostConfigs::restore_to_new_site( $server, (int) $request['id'], (string) $request['environment'], (string) $request['backup_id'],
		(string) ( $params['name'] ?? '' ), get_current_user_id(), ! empty( $params['cron'] ) );
	if ( is_wp_error( $created ) ) {
		return $created;
	}
	return $created + [ 'token' => CaptainCore\Run::task( [ 'host', 'site', 'create', (string) $created['site_id'] ] ) ];
}

// One container's page: its programs, traffic, both Caddyfiles and metrics
// from the node (CLI `node container`), plus the environment it hosts and
// that environment's hosting configuration.
function captaincore_server_container_env( $server_id, $ct ) {
	global $wpdb;
	foreach ( $wpdb->get_results( $wpdb->prepare(
		"SELECT environment_id, details FROM {$wpdb->base_prefix}captaincore_environments WHERE server_id = %d", $server_id ) ) as $row ) {
		$d = json_decode( (string) $row->details );
		if ( ! empty( $d->container ) && $d->container === $ct ) {
			return CaptainCore\Environments::get( (int) $row->environment_id );
		}
	}
	return null;
}

function captaincore_servers_container_func( $request ) {
	$id     = (int) $request['id'];
	$ct     = (string) $request['ct'];
	$server = CaptainCore\Servers::get( $id );
	if ( ! $server ) {
		return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	$range = in_array( $request['range'], [ '1h', '24h', '7d' ], true ) ? $request['range'] : '1h';
	$res   = CaptainCore\Run::execute( [ 'node', 'container', (string) $id, $ct, '--range=' . $range ] );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$lines = array_filter( explode( "\n", trim( (string) ( $res['response'] ?? '' ) ) ) );
	$data  = json_decode( (string) end( $lines ) );
	if ( ! $data || ( $data->status ?? '' ) !== 'ok' ) {
		$msg = $data->error ?? substr( (string) ( $res['response'] ?? '' ), 0, 300 );
		return new WP_Error( 'container_unavailable', 'Could not read the container: ' . $msg, [ 'status' => 502 ] );
	}
	unset( $data->status );
	$data->server = CaptainCore\Servers::present( $server );
	$data->site   = null;
	$data->hosting = null;
	$env = captaincore_server_container_env( $id, $ct );
	if ( $env ) {
		$site = CaptainCore\Sites::get( (int) $env->site_id );
		$last = CaptainCore\HostConfigs::latest( $env->environment_id );
		$data->site = [ 'site_id' => (int) $env->site_id, 'name' => $site ? $site->name : '', 'site' => $site ? $site->site : '',
			'environment' => $env->environment, 'home_url' => $env->home_url, 'stack' => CaptainCore\HostConfigs::stack( $env ),
			'ssh_user' => (string) $env->username ];
		$data->hosting = [
			'config'     => CaptainCore\HostConfigs::for_browser( CaptainCore\HostConfigs::current( $env ) ),
			'revision'   => $last ? (int) $last->revision : 0,
			'status'     => $last ? $last->status : 'default',
			'applied_at' => $last ? $last->applied_at : null,
			'result'     => $last && $last->result ? json_decode( $last->result ) : null,
		];
	}
	return $data;
}

// Restart one program in a container (php, database, cron, app-<name>) or
// the whole container. Synchronous: a few seconds, then the site's health.
function captaincore_servers_container_restart_func( $request ) {
	$id = (int) $request['id'];
	$ct = (string) $request['ct'];
	if ( ! CaptainCore\Servers::get( $id ) ) {
		return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	$what = (string) ( $request->get_json_params()['what'] ?? '' );
	if ( ! preg_match( '/^(php|database|cron|container|app-[a-z][a-z0-9-]{0,19})$/', $what ) ) {
		return new WP_Error( 'invalid', 'Restart php, database, cron, an app or the container.', [ 'status' => 400 ] );
	}
	$res = CaptainCore\Run::execute( [ 'node', 'restart', (string) $id, $ct, $what ] );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$lines = array_filter( explode( "\n", trim( (string) ( $res['response'] ?? '' ) ) ) );
	$data  = json_decode( (string) end( $lines ) );
	if ( ! $data || ( $data->status ?? '' ) !== 'ok' ) {
		return new WP_Error( 'restart_failed', 'Restart failed: ' . ( $data->error ?? substr( (string) ( $res['response'] ?? '' ), 0, 300 ) ), [ 'status' => 502 ] );
	}
	$env = captaincore_server_container_env( $id, $ct );
	if ( $env ) {
		$labels = [ 'php' => 'PHP', 'database' => 'MariaDB', 'cron' => 'WP-Cron', 'container' => 'the container' ];
		CaptainCore\ProcessLog::insert( 'Restarted ' . ( $labels[ $what ] ?? substr( $what, 4 ) ) . ' on ' . $ct, (int) $env->site_id );
	}
	return [ 'restarted' => $what, 'health' => (string) ( $data->health ?? '' ) ];
}

// Servers → right-click a container → Delete now: a parked container (a
// removed site) or an old root (what a rebuild replaced) is deleted with its
// volumes instead of waiting its 7 days; a container no site environment uses
// (scratch) is parked first, then deleted. A container a site still runs in
// is refused: that goes through Remove from this server (a last backup, DNS,
// the site marked inactive). The body repeats the container name.
function captaincore_servers_container_purge_func( $request ) {
	$id = (int) $request['id'];
	$ct = (string) $request['ct'];
	if ( ! CaptainCore\Servers::get( $id ) ) {
		return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	if ( (string) ( $request->get_json_params()['confirm'] ?? '' ) !== $ct ) {
		return new WP_Error( 'confirm', 'Confirm with the container name.', [ 'status' => 400 ] );
	}
	if ( preg_match( '/^build-php8\d$/', $ct ) ) {
		return new WP_Error( 'invalid', 'An image build is not a site container.', [ 'status' => 400 ] );
	}
	$parked = (bool) preg_match( '/-(removed-\d{8}|oldroot-\d{14})$/', $ct );
	if ( ! $parked && captaincore_server_container_env( $id, $ct ) ) {
		return new WP_Error( 'in_use', 'A site runs in this container. Use Remove from this server instead.', [ 'status' => 409 ] );
	}
	$args = [ 'node', 'purge', (string) $id, $ct, '--json' ];
	if ( ! $parked ) {
		$args[] = '--park';
	}
	$res = CaptainCore\Run::execute( $args );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$lines = array_filter( explode( "\n", trim( (string) ( $res['response'] ?? '' ) ) ) );
	$data  = json_decode( (string) end( $lines ) );
	if ( ! $data || ( $data->status ?? '' ) !== 'ok' ) {
		return new WP_Error( 'purge_failed', 'Could not delete ' . $ct . ': ' . ( $data->error ?? substr( (string) ( $res['response'] ?? '' ), 0, 300 ) ), [ 'status' => 502 ] );
	}
	CaptainCore\ActivityLog::log( 'deleted', 'server', $id, $ct, 'Deleted container ' . $ct . ' and its volumes' );
	return [ 'purged' => array_values( (array) ( $data->purged ?? [] ) ), 'container' => (string) ( $data->container ?? $ct ) ];
}

// Container page → Install WordPress on a plain site: the CLI's
// `host wordpress install` (backup, MariaDB on, files moved aside, install,
// `/api host-wordpress-installed`, apply, sync) as a job the dashboard streams.
function captaincore_servers_container_wordpress_func( $request ) {
	$id  = (int) $request['id'];
	$ct  = (string) $request['ct'];
	$env = CaptainCore\Servers::get( $id ) ? captaincore_server_container_env( $id, $ct ) : null;
	if ( ! $env ) {
		return new WP_Error( 'not_found', 'No site environment runs in that container.', [ 'status' => 404 ] );
	}
	if ( CaptainCore\HostConfigs::stack( $env ) !== 'plain' || strtolower( $env->environment ) !== 'production' ) {
		return new WP_Error( 'invalid', 'WordPress can only be installed on a plain site\'s production environment.', [ 'status' => 400 ] );
	}
	$site = CaptainCore\Sites::get( (int) $env->site_id );
	if ( ! $site ) {
		return new WP_Error( 'not_found', 'Site not found.', [ 'status' => 404 ] );
	}
	CaptainCore\ProcessLog::insert( 'Installing WordPress on ' . $ct, (int) $env->site_id );
	return [ 'token' => CaptainCore\Run::task( [ 'host', 'wordpress', 'install', $site->site ] ) ];
}

// Recent lines from a fixed list of server log sources (CLI `node logs`).
function captaincore_servers_logs_func( $request ) {
	$id     = (int) $request['id'];
	$source = (string) $request['source'];
	$lines  = max( 10, min( 2000, (int) ( $request['lines'] ?: 200 ) ) );
	if ( ! CaptainCore\Servers::get( $id ) ) {
		return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	if ( ! preg_match( '/^(edge|ssh|backups|kernel|incus|updates|ct:[a-z0-9][a-z0-9-]{0,62}:(php|database|ssh|cron|app-[a-z][a-z0-9-]{0,19}))$/', $source ) ) {
		return new WP_Error( 'invalid', 'Unknown log source.', [ 'status' => 400 ] );
	}
	$res = CaptainCore\Run::execute( [ 'node', 'logs', (string) $id, $source, '--lines=' . $lines ] );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$out  = array_filter( explode( "\n", trim( (string) ( $res['response'] ?? '' ) ) ) );
	$data = json_decode( (string) end( $out ) );
	if ( ! $data || ( $data->status ?? '' ) !== 'ok' ) {
		return new WP_Error( 'logs_unavailable', 'Could not read the log.', [ 'status' => 502 ] );
	}
	return [ 'source' => $source, 'text' => (string) $data->text ];
}

// Sign-in protection on a server: the addresses blocked from signing in
// right now (GET), or one of them unblocked (POST address=...).
function captaincore_servers_guard_func( $request ) {
	$id = (int) $request['id'];
	if ( ! CaptainCore\Servers::get( $id ) ) {
		return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	$args = [ 'node', 'guard', (string) $id, '--json' ];
	if ( $request->get_method() === 'POST' ) {
		$address = trim( (string) ( $request->get_json_params()['address'] ?? '' ) );
		if ( ! filter_var( $address, FILTER_VALIDATE_IP ) ) {
			return new WP_Error( 'invalid', 'Not an address.', [ 'status' => 400 ] );
		}
		$args = [ 'node', 'unblock', (string) $id, $address, '--json' ];
	}
	$res = CaptainCore\Run::execute( $args );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$out  = array_filter( explode( "\n", trim( (string) ( $res['response'] ?? '' ) ) ) );
	$data = json_decode( (string) end( $out ) );
	if ( ! $data || ( $data->status ?? '' ) !== 'ok' ) {
		return new WP_Error( 'guard_unavailable', 'Could not read sign-in protection on the server.', [ 'status' => 502 ] );
	}
	return [ 'blocked' => $data->blocked ?? [], 'jails' => $data->jails ?? new stdClass(), 'now' => (int) ( $data->now ?? time() ) ];
}

// Apply the hosting configuration of every site on a server again, as one job.
function captaincore_servers_apply_all_func( $request ) {
	$id = (int) $request['id'];
	if ( ! CaptainCore\Servers::get( $id ) ) {
		return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	return [ 'token' => CaptainCore\Run::task( [ 'host', 'apply', '--all', '--server=' . $id ] ) ];
}

function captaincore_servers_get_func( $request ) {
	$row = CaptainCore\Servers::get( (int) $request['id'] );
	if ( ! $row ) {
		return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	return CaptainCore\Servers::present( $row );
}

function captaincore_servers_create_func( $request ) {
	$params = $request->get_json_params();
	$data   = CaptainCore\Servers::sanitize( $params['server'] ?? $params ?? [] );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$now                = current_time( 'mysql' );
	$data['details']    = wp_json_encode( (object) [] );
	$data['created_at'] = $now;
	$data['updated_at'] = $now;
	$id = CaptainCore\Servers::insert( $data );
	if ( ! $id ) {
		return new WP_Error( 'db_error', 'Could not save the server.', [ 'status' => 500 ] );
	}
	return CaptainCore\Servers::present( CaptainCore\Servers::get( $id ) );
}

function captaincore_servers_update_func( $request ) {
	$id       = (int) $request['id'];
	$existing = CaptainCore\Servers::get( $id );
	if ( ! $existing ) {
		return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	$params = $request->get_json_params();
	$data   = CaptainCore\Servers::sanitize( $params['server'] ?? $params ?? [], $existing );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$data['updated_at'] = current_time( 'mysql' );
	CaptainCore\Servers::update( $data, [ 'server_id' => $id ] );
	return CaptainCore\Servers::present( CaptainCore\Servers::get( $id ) );
}

function captaincore_servers_delete_func( $request ) {
	$id = (int) $request['id'];
	if ( ! CaptainCore\Servers::get( $id ) ) {
		return new WP_Error( 'not_found', 'Server not found.', [ 'status' => 404 ] );
	}
	CaptainCore\Servers::delete( $id );
	return [ 'deleted' => $id ];
}

function captaincore_keys_func( $request ) {

	$current_user = wp_get_current_user();
	$role_check   = in_array( 'administrator', $current_user->roles );

	// Checks for a current user. If admin found pass
	if ( $current_user && $role_check ) {
		// `primary` is the key the CLI falls back to (the default_key
		// configuration). `main` is per user and can disagree with it.
		$default_key = (string) ( CaptainCore\Configurations::get()->default_key ?? '' );
		$keys        = ( new CaptainCore\Keys )->all( "title", "ASC" );
		foreach ( $keys as $key ) {
			$key->primary = $default_key !== '' && (string) $key->key_id === $default_key;
		}
		return $keys;
	}
	return [];

}

/**
 * The MD5 fingerprint `captaincore key add` prints on success, or '' when the
 * CLI did not install the key. Its output is then an error message, or empty
 * when the CLI server could not be reached. Before this check that output was
 * saved as the key's fingerprint and the dashboard showed the key as added.
 */
function captaincore_key_fingerprint_from_cli( $response ) {
	$response = is_string( $response ) ? trim( $response ) : '';
	return preg_match( '/^(?:[0-9a-f]{2}:){15}[0-9a-f]{2}$/', $response ) ? $response : '';
}

function captaincore_key_install_error( $response ) {
	$detail = is_string( $response ) ? trim( preg_replace( '/^Error:\s*/', '', strtok( trim( $response ), "\n" ) ) ) : '';
	if ( $detail === '' ) {
		$detail = 'the CLI server did not respond.';
	}
	return new WP_Error( 'captaincore_key_install_failed', 'The SSH key was not installed: ' . $detail, [ 'status' => 400 ] );
}

function captaincore_keys_create_func( WP_REST_Request $request ) {
	$key      = (object) $request->get_json_params();
	$time_now = date( 'Y-m-d H:i:s' );
	$user_id  = get_current_user_id();

	$new_key = [
		'user_id'    => $user_id,
		'title'      => $key->title,
		'updated_at' => $time_now,
		'created_at' => $time_now,
		'main'       => 0,
	];

	$look_for_default = ( new CaptainCore\Keys )->where( [ "user_id" => $user_id, "main" => "1" ] );
	if ( empty( $look_for_default ) ) {
		$new_key['main'] = 1;
	}

	$key_id  = ( new CaptainCore\Keys )->insert( $new_key );
	$ssh_key = base64_encode( $key->key );
	$response    = CaptainCore\Run::CLI( "key add $ssh_key --id=$key_id" );
	$fingerprint = captaincore_key_fingerprint_from_cli( $response );
	if ( $fingerprint === '' ) {
		( new CaptainCore\Keys )->delete( $key_id );
		return captaincore_key_install_error( $response );
	}

	$key_update = [ 'fingerprint' => $fingerprint ];
	( new CaptainCore\Keys )->update( $key_update, [ "key_id" => $key_id ] );

	return ( new CaptainCore\Keys )->get( $key_id );
}

function captaincore_keys_update_func( WP_REST_Request $request ) {
	$key      = (object) $request->get_json_params();
	$key_id   = intval( $request['id'] );
	$time_now = date( 'Y-m-d H:i:s' );
	$user_id  = get_current_user_id();

	$key_update = [
		'title'      => $key->title,
		'updated_at' => $time_now,
	];

	$look_for_default = ( new CaptainCore\Keys )->where( [ "user_id" => $user_id, "main" => "1" ] );
	if ( empty( $look_for_default ) ) {
		$key_update['main'] = 1;
	}

	( new CaptainCore\Keys )->update( $key_update, [ "key_id" => $key_id ] );

	if ( ! empty( $key->key ) ) {
		$ssh_key     = base64_encode( $key->key );
		$response    = CaptainCore\Run::CLI( "key add $ssh_key --id={$key_id}" );
		$fingerprint = captaincore_key_fingerprint_from_cli( $response );
		if ( $fingerprint === '' ) {
			return captaincore_key_install_error( $response );
		}
		( new CaptainCore\Keys )->update( [ 'fingerprint' => $fingerprint ], [ "key_id" => $key_id ] );
	}

	return ( new CaptainCore\Keys )->get( $key_id );
}

function captaincore_keys_delete_func( WP_REST_Request $request ) {
	$key_id = intval( $request['id'] );
	( new CaptainCore\Keys )->delete( $key_id );
	CaptainCore\Run::CLI( "key delete --id={$key_id}" );
	return [ 'deleted' => true ];
}

function captaincore_keys_set_primary_func( WP_REST_Request $request ) {
	$key_id   = intval( $request['id'] );
	$time_now = date( 'Y-m-d H:i:s' );
	$user_id  = get_current_user_id();

	$look_for_default = ( new CaptainCore\Keys )->where( [ "user_id" => $user_id, "main" => "1" ] );
	if ( ! empty( $look_for_default ) ) {
		foreach ( $look_for_default as $key_primary ) {
			( new CaptainCore\Keys )->update( [ 'main' => 0 ], [ "key_id" => $key_primary->key_id ] );
		}
	}

	( new CaptainCore\Keys )->update( [ 'main' => 1, 'updated_at' => $time_now ], [ "key_id" => $key_id ] );

	$configurations = ( new CaptainCore\Configurations )->get();
	// Stored as a string: the CLI uses default_key as the key file name, and
	// CLIs up to 1.0.0 decoded a JSON number to "", dropping the key from ssh -i.
	$configurations->default_key = (string) $key_id;
	update_site_option( 'captaincore_configurations', json_encode( $configurations ) );
	( new CaptainCore\Configurations )->sync();

	return [ 'success' => true ];
}

function captaincore_defaults_func( $request ) {

	$current_user = wp_get_current_user();
	$role_check   = in_array( 'administrator', $current_user->roles );

	// Checks for a current user. If admin found pass
	if ( $current_user && $role_check ) {
		return ( new CaptainCore\Defaults )->get();
	}
	return [];

}

function captaincore_site_snapshots_func( $request ) {
	$site_id = $request['id'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$results = ( new CaptainCore\Site( $site_id ))->snapshots();
	return $results;
}

function captaincore_filters_sites_func( WP_REST_Request $request ) {
    $filters       = $request->get_json_params();
    $sites_handler = new CaptainCore\Sites();
    $results       = $sites_handler->fetch_sites_matching_filters( $filters );
    return [ "results" => $results ];
}

function captaincore_site_filters_func( WP_REST_Request $request ) {
    return ( new CaptainCore\Environments )->filters();
}

function captaincore_filter_versions_func( $request ) {
	$name     = str_replace( "%20", " ", $request['name'] ?? '' );
	$filters  = explode( ",", $name );
	$response = ( new CaptainCore\Environments )->filters_for_versions( $filters );
	return $response;
}

function captaincore_filter_statuses_func( $request ) {
	$name     = str_replace( "%20", " ", $request['name'] ?? '' );
	$filters  = explode( ",", $name );
	$response = ( new CaptainCore\Environments )->filters_for_statuses( $filters );
	return $response;
}

function captaincore_filter_sites_func( $request ) {
	$name     = str_replace( "%20", " ", $request['name'] ?? '' );
	$statuses = $request['statuses'] ?? '';
	$statuses = explode( ",", $statuses );
	$versions = $request['versions'] ?? '';
	$versions = explode( ",", $versions );
	foreach ($statuses as $key => $value) {
		$value = explode( "+", $value );
		$statuses[ $key ] = [
			"type" => $value[2],
			"slug" => $value[1],
			"name" => $value[0],
		];
	}
	foreach ($versions as $key => $value) {
		$value = explode( "+", $value );
		$versions[ $key ] = [
			"type" => $value[2],
			"slug" => $value[1],
			"name" => $value[0],
		];
	}
	$sites = ( new CaptainCore\Sites )->fetch_sites_matching_versions_statuses( [
		"filter"   => $name,
		"versions" => $versions,
		"statuses" => $statuses,
	] );
	$response = [
		"filters" => $filters,
		"sites" => $sites
	];
	return $response;
}

function captaincore_site_captures_new_func( $request ) {
	$site_id     = $request['id'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$environment = strtolower( (string) $request['environment'] );
	if ( ! CaptainCore\Environments::valid_name( $environment ) || ! CaptainCore\Environments::for_site( $site_id, $environment ) ) {
		return new WP_Error( 'invalid_environment', 'Invalid environment.', [ 'status' => 400 ] );
	}
	$site        = new CaptainCore\Site( $site_id );

	// Remote Sync
	captaincore_run_background_command( "capture generate $site_id-$environment" );
	return $site_id;
}

function captaincore_site_grant_access_func( $request ) {
	$site_id             = $request['id'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$account_ids         = $request['account_ids'];
	if ( is_string( $account_ids ) ) {
		$account_ids = [ $account_ids ];
	}

	foreach ( $account_ids as $account_id ) {
		if ( ! ( new CaptainCore\User )->is_admin() && ! captaincore_verify_permissions_account( $account_id ) ){ 
			return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
		}
	}

	$site                = new CaptainCore\Site( $site_id );
	$accountsite         = new CaptainCore\AccountSite();
	$current_account_ids = array_column ( $accountsite->where( [ "site_id" => $site_id ] ), "account_id" );
	$account_ids         = array_unique(array_merge( $account_ids, $current_account_ids ) );
	$site->assign_accounts( $account_ids );
	return $site_id;
}

function captaincore_site_remote_sync_func( $request ) {
	$site_id = intval( $request['id'] );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}

	// dry_run diffs without writing — the edit dialog uses it to preview what
	// the provider would change before an operator commits.
	$dry_run = filter_var( $request->get_param( 'dry_run' ), FILTER_VALIDATE_BOOLEAN );
	$result  = ( new CaptainCore\Site( $site_id ) )->remote_sync( $dry_run );
	// Hand back the reconciled rows so the caller can repaint without a
	// second round trip.
	if ( ! $dry_run && ! empty( $result['status'] ) && $result['status'] === 'updated' ) {
		$result['environments'] = ( new CaptainCore\Site( $site_id ) )->environments();
	}
	return rest_ensure_response( $result );
}

function captaincore_site_environment_monitor_update_func( $request ) {
	$site_id = $request['id'];

	// Administrators only. The uptime monitor is an operator concern (it
	// pages the operator, not the customer), and the legacy UI only surfaced
	// the switch to operators; the route itself was never gated that way.
	if ( ! ( new CaptainCore\User )->is_admin() ) {
		return new WP_Error( 'permission_denied', 'Only administrators can change the uptime monitor.', [ 'status' => 403 ] );
	}

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$environment     = $request['environment'];
	$environment_id  = ( new CaptainCore\Site( $site_id ) )->fetch_environment_id( $environment );
	if ( empty( $environment_id ) ) {
		return new WP_Error( 'not_found', 'Environment not found', [ 'status' => 404 ] );
	}
	$monitor         = filter_var( $request['monitor'], FILTER_VALIDATE_BOOLEAN ) ? '1' : '0';
	$time_now        = date("Y-m-d H:i:s");
	$environment_update = [
		'monitor_enabled' => $monitor,
		'updated_at'      => $time_now,
	];

	( new CaptainCore\Environments )->update( $environment_update, [ "environment_id" => $environment_id ] );

	$site_row = CaptainCore\Sites::get( $site_id );
	$name     = $site_row->name ?? "site {$site_id}";
	$state    = $monitor === '1' ? 'on' : 'off';
	CaptainCore\ActivityLog::log( 'monitor_' . $state, 'site', $site_id, $name, "Turned uptime monitor {$state} for {$name} ({$environment})", [ 'environment' => $environment ], $site_row->customer_id ?? null );

	captaincore_run_background_command( "site sync $site_id" );

	return [
		'site_id'         => (int) $site_id,
		'environment'     => $environment,
		'monitor_enabled' => $monitor,
	];
}

function captaincore_site_environment_performance_monitor_toggle_func( $request ) {
	$site_id     = $request['id'];
	$environment = $request['environment'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$environment = strtolower( (string) $environment );
	if ( ! CaptainCore\Environments::valid_name( $environment ) || ! CaptainCore\Environments::for_site( $site_id, $environment ) ) {
		return new WP_Error( 'invalid_environment', 'Invalid environment.', [ 'status' => 400 ] );
	}

	$params  = $request->get_json_params();
	$enabled = ! empty( $params['enabled'] );
	$action  = $enabled ? 'activate' : 'deactivate';

	captaincore_run_background_command( "performance-monitor $action $site_id-$environment" );

	return [ 'status' => 'success', 'action' => $action ];
}

function captaincore_site_environment_performance_monitor_fetch_func( $request ) {
	$site_id     = $request['id'];
	$environment = $request['environment'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$environment = strtolower( (string) $environment );
	if ( ! CaptainCore\Environments::valid_name( $environment ) || ! CaptainCore\Environments::for_site( $site_id, $environment ) ) {
		return new WP_Error( 'invalid_environment', 'Invalid environment.', [ 'status' => 400 ] );
	}

	$hours   = ! empty( $request['hours'] ) ? intval( $request['hours'] ) : 0;
	$format  = ! empty( $request['format'] ) ? sanitize_text_field( $request['format'] ) : '';
	$command = "performance-monitor fetch $site_id-$environment";
	if ( $hours > 0 ) {
		$command .= " --hours=$hours";
	}
	if ( $format === 'raw' ) {
		$command .= " --format=raw";
	}
	$result = CaptainCore\Run::execute( $command );

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$response = $result['response'] ?? '';

	if ( empty( $response ) ) {
		return new WP_Error( 'no_data', 'No performance monitor data available.', [ 'status' => 404 ] );
	}

	$data = json_decode( $response, true );

	if ( json_last_error() !== JSON_ERROR_NONE ) {
		return new WP_Error( 'parse_error', 'Failed to parse monitor data.', [ 'status' => 500 ] );
	}

	return $data;
}

function captaincore_site_captures_update_func( $request ) {
	$site_id     = $request['id'];
	$auth        = empty( $request['auth'] ) ? "" : $request['auth'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$environment = $request['environment'];
	$site        = new CaptainCore\Site( $site_id );
	$time_now    = date("Y-m-d H:i:s");
	$pages       = $request['pages'];

	// Make sure home page is added
	$home_found = false;
	foreach ( $pages as $page ) {
		if ( $page["page"] == "/" ) {
			$home_found = true;
		}
	}
	if ( ! $home_found ) {
		array_unshift( $pages, [ "page" => "/" ] );
	}

	$pages = json_encode( $pages );

	// Saves update settings for a site
	$environment_update = [
		'capture_pages' => $pages,
		'updated_at'    => $time_now,
	];

	$environment_id  = ( new CaptainCore\Site( $site_id ) )->fetch_environment_id( $environment );
	
	if ( ! empty( $auth['username'] ) ) {
		$fetch         = ( new CaptainCore\Environments )->get( $environment_id );
		$details       = ( isset( $fetch->details ) ? json_decode( $fetch->details ) : (object) [] );
		$details->auth = $auth;
		$environment_update['details'] = json_encode( $details );
	}

	( new CaptainCore\Environments )->update( $environment_update, [ "environment_id" => $environment_id ] );

	// Remote Sync
	captaincore_run_background_command( "site sync $site_id" );
	return $site->captures( $environment );
}

function captaincore_site_backup_update_func( $request ) {
	$site_id  = $request['id'];
	$settings = (object) $request->get_param( 'settings' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$site     = ( new CaptainCore\Sites() )->get( $site_id );
	$time_now = date("Y-m-d H:i:s");
	$details  = ( empty( $site->details ) ) ? (object) [] : json_decode( $site->details );

	$details->backup_settings = [
		"active"   => $settings->active,
		"interval" => $settings->interval,
		"mode"     => $settings->mode
	];
	
	// Saves update settings for a site
	$site_update = [
		'details'    => json_encode( $details ),
		'updated_at' => $time_now,
	];

	( new CaptainCore\Sites )->update( $site_update, [ "site_id" => $site_id ] );

	// Remote Sync
	captaincore_run_background_command( "site sync $site_id" );
	return ( new CaptainCore\Site( $site_id ) )->fetch()->backup_settings;
}

function captaincore_site_snapshot_download_func( $request ) {
	// Read the identifying values from the URL segments. WP_REST_Request ranks
	// a body/query field of the same name above the URL, and every one of these
	// feeds a permission decision.
	$url_params    = $request->get_url_params();
	$site_id       = (int) ( $url_params['id'] ?? 0 );
	$token         = (string) ( $url_params['token'] ?? '' );
	$snapshot_id   = (int) ( $url_params['snapshot_id'] ?? 0 );
	$snapshot_name = (string) ( $url_params['snapshot_name'] ?? '' );

	// The extension is optional in the route: the emailed link and the legacy
	// dashboard trim it, the dashboard's Download link keeps it. Normalize to
	// the stored name, which always ends in .zip.
	if ( strtolower( substr( $snapshot_name, -4 ) ) !== '.zip' ) {
		$snapshot_name .= '.zip';
	}

	// Verify Snapshot link is valid (constant-time token comparison).
	$db = new CaptainCore\Snapshots();
	$snapshot = $db->get( $snapshot_id );

	if ( ! $snapshot || $snapshot->snapshot_name !== $snapshot_name || (int) $snapshot->site_id !== (int) $site_id || empty( $snapshot->token ) || ! hash_equals( (string) $snapshot->token, (string) $token ) ) {
		return captaincore_snapshot_download_error( 'token_invalid', 'This download link is not valid any more. Open the site\'s Snapshots in Anchor Hosting for a current link.', 403 );
	}

	// The link is minted with a 24 hour expiry and emailed out, so it outlives
	// the mailbox it lands in. The interface only hid expired links client
	// side - enforce it here, where it counts.
	if ( empty( $snapshot->expires_at ) || strtotime( (string) $snapshot->expires_at ) < time() ) {
		return captaincore_snapshot_download_error( 'token_expired', 'This download link has expired. Open the site\'s Snapshots in Anchor Hosting for a new one.', 403 );
	}

	// The dispatch server answers with the signed storage URL, but it answers
	// with a plain error string when it cannot find the archive or is down.
	// Redirecting to that put the error text in the Location header and sent
	// the browser nowhere; say what happened instead.
	$snapshot_url = trim( (string) captaincore_snapshot_download_link( $snapshot_id ) );
	if ( ! preg_match( '#^https?://#i', $snapshot_url ) || ! wp_http_validate_url( $snapshot_url ) ) {
		return captaincore_snapshot_download_error( 'snapshot_unavailable', 'This snapshot\'s file is not in storage, so it cannot be downloaded. Please make a new snapshot, or contact support.', 502 );
	}
	wp_redirect( $snapshot_url );
	exit;
}

/**
 * A snapshot download that can't go ahead. People open these links in a
 * browser (the Download button, the "snapshot ready" email), so a browser
 * gets a short page that says what happened; scripts get the JSON error.
 */
function captaincore_snapshot_download_error( $code, $message, $status ) {
	$accept = (string) ( $_SERVER['HTTP_ACCEPT'] ?? '' );
	if ( stripos( $accept, 'text/html' ) === false ) {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
	status_header( (int) $status );
	nocache_headers();
	header( 'Content-Type: text/html; charset=utf-8' );
	$title = $status === 502 ? 'Snapshot unavailable' : 'Link not valid';
	echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title>'
		. '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f6f7f9;color:#1d2330;font:16px/1.5 system-ui,-apple-system,sans-serif}main{max-width:440px;margin:24px;padding:28px 30px;background:#fff;border:1px solid #e3e6ec;border-radius:14px}h1{margin:0 0 8px;font-size:20px}p{margin:0 0 16px;color:#4a5263}a{color:#1d4ed8}@media (prefers-color-scheme:dark){body{background:#12151c;color:#e6e9ef}main{background:#1a1f29;border-color:#2a3140}p{color:#a9b1c1}a{color:#7aa2ff}}</style></head>'
		. '<body><main><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $message ) . '</p><p><a href="' . esc_url( home_url( '/account/' ) ) . '">Open Anchor Hosting</a></p></main></body></html>';
	exit;
}

function captaincore_update_logs_get_func( $request ) {
	$site_id     = $request->get_param( 'site_id' );
	$environment = $request->get_param( 'environment' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$environment = strtolower( (string) $environment );
	if ( ! CaptainCore\Environments::valid_name( $environment ) || ! CaptainCore\Environments::for_site( $site_id, $environment ) ) {
		return new WP_Error( 'invalid_environment', 'Invalid environment.', [ 'status' => 400 ] );
	}

	// Route regex constrains these to [a-zA-Z0-9-]+, but read them from the URL
	// segment explicitly - a JSON body of the same name outranks the URL in
	// WP_REST_Request's parameter order.
	$url_params  = $request->get_url_params();
	$hash_before = preg_replace( '/[^a-zA-Z0-9-]/', '', (string) ( $url_params['hash_before'] ?? '' ) );
	$hash_after  = preg_replace( '/[^a-zA-Z0-9-]/', '', (string) ( $url_params['hash_after'] ?? '' ) );
	$command     = "update-log get $site_id-$environment $hash_before $hash_after";
	$response    = CaptainCore\Run::CLI( $command );
	return json_decode( $response );
}

/**
 * Read the quicksave hash from a request, constrained to what a hash can be.
 *
 * The `(?P<hash>[a-zA-Z0-9-]+)` in the route is NOT a validator: WP_REST_Request
 * resolves JSON, POST and GET parameters ahead of the URL segment, so a body or
 * query field of the same name silently outranks the path. A hash reaches the
 * CLI as a command argument, so an unconstrained one adds argv to a
 * fleet-privileged process. Take it from the URL segment only, and require it to
 * start with an alphanumeric so it can never land in a flag position either.
 *
 * @param WP_REST_Request $request Request to read from.
 * @return string Valid hash, or "" when the segment is missing or malformed.
 */
function captaincore_request_hash( $request ) {
	$url_params = $request->get_url_params();
	$hash       = (string) ( $url_params['hash'] ?? '' );
	return preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9-]*$/', $hash ) ? $hash : '';
}

function captaincore_quicksaves_get_func( $request ) {
	$site_id     = $request->get_param( 'site_id' );
	$environment = $request->get_param( 'environment' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$hash = captaincore_request_hash( $request );
	if ( $hash === '' ) {
		return new WP_Error( 'invalid_hash', 'Invalid quicksave.', [ 'status' => 400 ] );
	}
	return ( new CaptainCore\Quicksave( $site_id ) )->get( $hash, $environment );
}

function captaincore_quicksaves_changed_func( $request ) {
	$site_id     = $request->get_param( 'site_id' );
	$environment = $request->get_param( 'environment' );
	$match       = $request->get_param( 'match' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$hash = captaincore_request_hash( $request );
	if ( $hash === '' ) {
		return new WP_Error( 'invalid_hash', 'Invalid quicksave.', [ 'status' => 400 ] );
	}
	return ( new CaptainCore\Quicksave( $site_id ) )->changed( $hash, $environment, $match );
}

function captaincore_quicksaves_filediff_func( $request ) {
	$site_id     = $request->get_param( 'site_id' );
	$environment = $request->get_param( 'environment' );
	$file        = $request->get_param( 'file' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
	$hash = captaincore_request_hash( $request );
	if ( $hash === '' ) {
		return new WP_Error( 'invalid_hash', 'Invalid quicksave.', [ 'status' => 400 ] );
	}
	return ( new CaptainCore\Quicksave( $site_id ) )->filediff( $hash, $environment, $file );
}

function captaincore_quicksaves_rollback_func( $request ) {
	$site_id     = $request->get_param( 'site_id' );
	$environment = strtolower( $request->get_param( 'environment' ) ?? '' );
	$type        = $request->get_param( 'type' );
	$value       = empty( $request->get_param( 'value' ) ) ? "" : $request->get_param( 'value' );
	$version     = $request->get_param( 'version' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
	$hash = captaincore_request_hash( $request );
	if ( $hash === '' ) {
		return new WP_Error( 'invalid_hash', 'Invalid quicksave.', [ 'status' => 400 ] );
	}
	return ( new CaptainCore\Quicksave( $site_id ) )->rollback( $hash, $environment, $version, $type, $value );
}

function captaincore_quicksaves_sandbox_token_func( $request ) {
	$site_id          = $request->get_param( 'site_id' );
	$environment      = CaptainCore\Run::safe_environment( $request->get_param( 'environment' ) );
	$include_database = (bool) $request->get_param( 'include_database' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
	$hash = captaincore_request_hash( $request );
	if ( $hash === '' ) {
		return new WP_Error( 'invalid_hash', 'Invalid quicksave.', [ 'status' => 400 ] );
	}

	$token = wp_generate_password( 64, false );
	set_transient( "sandbox_{$token}", json_encode( [
		'site_id'          => $site_id,
		'hash'             => $hash,
		'environment'      => $environment,
		'include_database' => $include_database,
	] ), 30 * MINUTE_IN_SECONDS );

	$blueprint_url = home_url( "/wp-json/captaincore/v1/quicksaves/{$hash}/blueprint?token={$token}" );

	return [ 'token' => $token, 'blueprint_url' => $blueprint_url ];
}

function captaincore_quicksaves_blueprint_func( $request ) {
	$hash  = captaincore_request_hash( $request );
	$token = $request->get_param( 'token' );

	if ( empty( $token ) ) {
		return new WP_Error( 'missing_token', 'Token is required.', [ 'status' => 403 ] );
	}

	$transient = get_transient( "sandbox_{$token}" );
	if ( ! $transient ) {
		return new WP_Error( 'invalid_token', 'Token is invalid or expired.', [ 'status' => 403 ] );
	}

	$data = json_decode( $transient, true );
	if ( ! hash_equals( (string) ( $data['hash'] ?? '' ), $hash ) ) {
		return new WP_Error( 'hash_mismatch', 'Token does not match this quicksave.', [ 'status' => 403 ] );
	}

	// Carry the stored copy forward, not the request's. A transient minted
	// before this validation shipped could still hold an unconstrained hash,
	// and this value reaches the CLI as a command argument.
	$hash = (string) $data['hash'];
	if ( ! preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9-]*$/', $hash ) ) {
		return new WP_Error( 'invalid_hash', 'Invalid quicksave.', [ 'status' => 400 ] );
	}

	$include_database = ! empty( $data['include_database'] );
	$blueprint = ( new CaptainCore\Quicksave( $data['site_id'] ) )->blueprint( $hash, $data['environment'], $token, $include_database );
	$response  = new \WP_REST_Response( $blueprint, 200 );
	$response->header( 'Access-Control-Allow-Origin', '*' );
	return $response;
}

function captaincore_quicksaves_artifact_func( $request ) {
	$hash  = captaincore_request_hash( $request );
	$token = $request->get_param( 'token' );
	$type  = $request->get_param( 'type' );
	$name  = $request->get_param( 'name' );

	if ( empty( $token ) ) {
		return new WP_Error( 'missing_token', 'Token is required.', [ 'status' => 403 ] );
	}

	$transient = get_transient( "sandbox_{$token}" );
	if ( ! $transient ) {
		return new WP_Error( 'invalid_token', 'Token is invalid or expired.', [ 'status' => 403 ] );
	}

	$data = json_decode( $transient, true );
	if ( ! hash_equals( (string) ( $data['hash'] ?? '' ), $hash ) ) {
		return new WP_Error( 'hash_mismatch', 'Token does not match this quicksave.', [ 'status' => 403 ] );
	}

	// Use the stored copy, and re-validate it: a transient minted before this
	// validation shipped could hold an unconstrained hash, and this value is
	// about to become a CLI argument.
	$hash = (string) $data['hash'];
	if ( ! preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9-]*$/', $hash ) ) {
		return new WP_Error( 'invalid_hash', 'Invalid quicksave.', [ 'status' => 400 ] );
	}

	if ( ! in_array( $type, [ 'plugin', 'theme', 'database' ], true ) ) {
		return new WP_Error( 'invalid_type', 'Type must be "plugin", "theme", or "database".', [ 'status' => 400 ] );
	}

	$site_id     = $data['site_id'];
	// Re-normalize on read rather than trusting the stored copy - these two
	// commands are still the legacy string form, so the environment segment is
	// the one token that could otherwise add argv to the CLI invocation.
	$environment = CaptainCore\Run::safe_environment( $data['environment'] ?? '' );

	if ( $type === 'database' ) {
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Content-Type: application/sql' );
		header( 'Content-Disposition: attachment; filename="database.sql"' );
		CaptainCore\Run::CLI_Stream( [ 'quicksave', 'database', "{$site_id}-{$environment}", $hash ] );
		exit;
	}

	if ( ! preg_match( '/^[a-zA-Z0-9_-]+$/', $name ) ) {
		return new WP_Error( 'invalid_name', 'Invalid name.', [ 'status' => 400 ] );
	}

	header( 'Access-Control-Allow-Origin: *' );
	header( 'Content-Type: application/zip' );
	header( 'Content-Disposition: attachment; filename="' . $name . '.zip"' );
	CaptainCore\Run::CLI_Stream( [ 'quicksave', 'archive', "{$site_id}-{$environment}", $hash, "--{$type}={$name}" ] );
	exit;
}

function captaincore_extract_backup_download_url( $output ) {
	if ( ! is_string( $output ) || $output === '' ) {
		return '';
	}
	$lines    = array_reverse( preg_split( '/\R/', trim( $output ) ) );
	$fallback = '';
	foreach ( $lines as $line ) {
		$line = trim( $line );
		if ( preg_match( '#^https?://\S+$#i', $line ) ) {
			if ( stripos( $line, '.zip' ) !== false ) {
				return $line;
			}
			if ( $fallback === '' ) {
				$fallback = $line;
			}
		}
	}
	return $fallback;
}

function captaincore_site_backups_func( $request ) {
	$site_id = $request['id'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$options = [];

	$since = trim( (string) $request->get_param( 'since' ) );
	if ( $since !== '' ) {
		$since_ts = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since )
			? strtotime( $since . ' 00:00:00 UTC' )
			: strtotime( $since );
		if ( $since_ts === false ) {
			return new WP_Error( 'invalid_since', 'Invalid since date.', [ 'status' => 400 ] );
		}
		$options['since_ts'] = $since_ts;
	}

	$until = trim( (string) $request->get_param( 'until' ) );
	if ( $until !== '' ) {
		$until_ts = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until )
			? strtotime( $until . ' 23:59:59 UTC' )
			: strtotime( $until );
		if ( $until_ts === false ) {
			return new WP_Error( 'invalid_until', 'Invalid until date.', [ 'status' => 400 ] );
		}
		$options['until_ts'] = $until_ts;
	}

	$limit = $request->get_param( 'limit' );
	if ( $limit !== null && $limit !== '' ) {
		$limit_int = intval( $limit );
		if ( $limit_int < 1 ) {
			return new WP_Error( 'invalid_limit', 'limit must be a positive integer.', [ 'status' => 400 ] );
		}
		$options['limit'] = $limit_int;
	}

	$offset = $request->get_param( 'offset' );
	if ( $offset !== null && $offset !== '' ) {
		$offset_int = intval( $offset );
		if ( $offset_int < 0 ) {
			return new WP_Error( 'invalid_offset', 'offset must be 0 or greater.', [ 'status' => 400 ] );
		}
		$options['offset'] = $offset_int;
	}

	$fields_param = trim( (string) $request->get_param( 'fields' ) );
	if ( $fields_param !== '' ) {
		$fields = array_values( array_filter( array_map( 'trim', explode( ',', $fields_param ) ), function ( $f ) {
			return preg_match( '/^[a-zA-Z0-9_]+$/', $f ) === 1;
		} ) );
		if ( ! empty( $fields ) ) {
			$options['fields'] = $fields;
		}
	}

	$environment = $request['environment'];
	$site        = new CaptainCore\Site( $site_id );
	$total       = 0;
	$backups     = $site->backups( $environment, $options, $total );

	if ( ! is_array( $backups ) ) {
		return $backups;
	}

	$response = rest_ensure_response( $backups );
	$response->header( 'X-WP-Total', (string) $total );
	return $response;
}

function captaincore_site_sync_data_func( $request ) {
	$site_id     = $request['id'];
	$environment = $request['environment'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}
	$environment = strtolower( (string) $environment );
	if ( ! CaptainCore\Environments::valid_name( $environment ) || ! CaptainCore\Environments::for_site( $site_id, $environment ) ) {
		return new WP_Error( 'invalid_environment', 'Invalid environment.', [ 'status' => 400 ] );
	}
	$site        = ( new CaptainCore\Sites )->get( $site_id );

	// Safety net: an environment added in the last day may never have reached
	// the CLI (its push is one request with no queue behind it — a wedged core
	// server drops it). Re-push before dispatching, or sync-data answers
	// "Site '<slug>-staging' not found". Synchronous so the task sees it.
	foreach ( ( new CaptainCore\Environments )->where( [ "site_id" => $site_id ] ) as $env ) {
		if ( strtolower( $env->environment ) === $environment && strtotime( $env->created_at ) > time() - DAY_IN_SECONDS ) {
			CaptainCore\Run::CLI( "site sync $site_id" );
			break;
		}
	}

	return CaptainCore\Run::task( "sync-data {$site->site}-{$environment}" );
}

function captaincore_quicksaves_search_func( $request ) {
	$site_id     = $request->get_param( 'site_id' );
	$environment = $request->get_param( 'environment' );
	$search      = $request->get_param( 'search' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	return ( new CaptainCore\Quicksave( $site_id ) )->search( $search, $environment );
}

function captaincore_site_backups_get_func( $request ) {
	$site_id = $request['id'];
	$file    = $request->get_param( 'file' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	// Constrained even though it is now passed as a discrete argv element: a
	// value starting with "-" would still occupy a flag position on the CLI.
	$backup_id = (string) $request['backup_id'];
	if ( ! preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/', $backup_id ) ) {
		return new WP_Error( 'invalid_backup', 'Invalid backup.', [ 'status' => 400 ] );
	}
	$environment = $request['environment'];
	$site        = new CaptainCore\Site( $site_id );
	if ( ! empty( $file ) ) {
		// Accept a base64url-encoded path so literal filenames (e.g. wp-config.php)
		// never appear in the URL where Cloudflare's WAF would block them. Plain-text
		// paths still work as a fallback since non-base64 input is left untouched.
		$decoded = base64_decode( strtr( $file, '-_', '+/' ), true );
		if ( false !== $decoded && '' !== $decoded ) {
			$file = $decoded;
		}
		return $site->backup_show_file( $backup_id, $file, $environment );
	}
	$resolved = $site->resolve_backup_id( $backup_id, $environment );
	if ( is_wp_error( $resolved ) ) {
		return $resolved;
	}
	return $site->backup_get( $resolved, $environment );
}

function captaincore_site_logs_archive_list_func( $request ) {
	$site_id     = $request['id'];
	$environment = $request['environment'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$site = new CaptainCore\Site( $site_id );
	return $site->logs_archive_list( $environment );
}

function captaincore_site_logs_archive_get_func( $request ) {
	$site_id     = $request['id'];
	$environment = $request['environment'];
	$file        = $request->get_param( 'file' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	if ( empty( $file ) ) {
		return new WP_Error( 'missing_file', 'Missing file parameter', [ 'status' => 400 ] );
	}

	if ( ! preg_match( '/^(access|error)\.log-\d{4}-\d{2}-\d{2}-\d+(\.gz)?$/', $file ) ) {
		return new WP_Error( 'invalid_file', 'Invalid file name', [ 'status' => 400 ] );
	}

	$site = new CaptainCore\Site( $site_id );
	return $site->logs_archive_get( $file, $environment );
}

function captaincore_site_logs_archive_view_func( $request ) {
	$site_id     = $request['id'];
	$environment = $request['environment'];
	$file        = $request->get_param( 'file' );
	$lines       = intval( $request->get_param( 'lines' ) );
	$lines       = ( $lines > 0 && $lines <= 5000 ) ? $lines : 1000;

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	if ( empty( $file ) ) {
		return new WP_Error( 'missing_file', 'Missing file parameter', [ 'status' => 400 ] );
	}

	if ( ! preg_match( '/^(access|error)\.log-\d{4}-\d{2}-\d{2}-\d+(\.gz)?$/', $file ) ) {
		return new WP_Error( 'invalid_file', 'Invalid file name', [ 'status' => 400 ] );
	}

	// Resolve a signed B2 link via the CLI, then fetch and decompress
	// server-side — the bucket has no CORS rules, so the browser can't fetch
	// the signed URL itself.
	$site   = new CaptainCore\Site( $site_id );
	$result = $site->logs_archive_get( $file, $environment );
	$link   = is_object( $result ) && ! empty( $result->link ) ? $result->link : '';
	if ( empty( $link ) ) {
		$error = is_object( $result ) && ! empty( $result->error ) ? $result->error : 'Could not resolve the archived file.';
		return new WP_Error( 'link_failed', $error, [ 'status' => 502 ] );
	}

	$response = wp_remote_get( $link, [ 'timeout' => 60 ] );
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'fetch_failed', 'Could not fetch the archived file.', [ 'status' => 502 ] );
	}
	$body = wp_remote_retrieve_body( $response );
	if ( substr( $file, -3 ) === '.gz' ) {
		$body = gzdecode( $body );
		if ( $body === false ) {
			return new WP_Error( 'gunzip_failed', 'Could not decompress the archived file.', [ 'status' => 502 ] );
		}
	}

	$all       = explode( "\n", rtrim( $body, "\n" ) );
	$total     = count( $all );
	$truncated = $total > $lines;
	$tail      = $truncated ? array_slice( $all, -$lines ) : $all;

	return [
		'file'      => $file,
		'total'     => $total,
		'truncated' => $truncated,
		'content'   => implode( "\n", $tail ),
	];
}

function captaincore_site_invite_preview_func( $request ) {
    $site_id = $request['id'];
    
    // 1. Security Check: Does current user have access to this specific site?
    if ( ! captaincore_verify_permissions( $site_id ) ) {
        return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
    }

    $site = CaptainCore\Sites::get( $site_id );
    if ( ! $site ) {
        return new WP_Error( 'not_found', 'Site not found.', [ 'status' => 404 ] );
    }

    // 2. Resolve to Customer Account (permissions are linked to accounts)
    $account_id = $site->customer_id;
    if ( empty( $account_id ) ) {
        $account_id = $site->account_id;
    }

    // 3. Calculate Scope (Run as admin privilege to get accurate counts of what is being shared)
    $account_obj = new CaptainCore\Account( $account_id, true );
    
    $all_sites   = $account_obj->sites();
    $all_domains = $account_obj->domains();
    $account_rec = CaptainCore\Accounts::get( $account_id );

    $site_count   = count( $all_sites );
    $domain_count = count( $all_domains );

    // 4. Check if current user has full access to this account
    // This determines if they see the specific list or just the counts
    $user_id = get_current_user_id();
    $user    = new CaptainCore\User( $user_id );
    $has_account_access = $user->verify_accounts( [ $account_id ] );

    // The account name and totals describe the owning account, which is not
    // necessarily the caller's, so they follow the same test as the lists.
    return [
        'site_name'          => $site->name,
        'account_name'       => $has_account_access ? $account_rec->name : '',
        'total_sites'        => $has_account_access ? $site_count : null,
        'total_domains'      => $has_account_access ? $domain_count : null,
        'has_account_access' => $has_account_access,
        'sites_list'         => $has_account_access ? $all_sites : [],
        'domains_list'       => $has_account_access ? $all_domains : [],
    ];
}

/**
 * Whether the current user may bring other people to a site: full or
 * full-billing on an account that grants it (the owning account, the customer
 * account, or one it is shared with). Reaching the site is checked separately.
 */
function captaincore_can_share_site( $site ) {
    $user = new CaptainCore\User;
    if ( $user->is_admin() ) {
        return true;
    }
    $granting = [ (int) $site->account_id, (int) $site->customer_id ];
    foreach ( ( new CaptainCore\AccountSite )->where( [ "site_id" => $site->site_id ] ) as $pivot ) {
        $granting[] = (int) $pivot->account_id;
    }
    foreach ( array_filter( array_unique( $granting ) ) as $granting_id ) {
        if ( ! $user->verify_accounts( [ $granting_id ] ) ) {
            continue;
        }
        if ( in_array( $user->account_level( $granting_id ), [ 'full-billing', 'full' ], true ) ) {
            return true;
        }
    }
    return false;
}

function captaincore_site_invite_func( $request ) {
    $site_id = $request['id'];
    $email   = $request->get_param('email');
    // Same tiers the account invite offers; billing ownership is never granted by invite.
    $level   = $request->get_param( 'level' );
    if ( ! in_array( $level, [ 'full', 'sites-only', 'domains-only' ], true ) ) {
        $level = 'full';
    }

    if ( ! is_email( $email ) ) {
        return new WP_Error( 'invalid_email', 'Invalid email address.', [ 'status' => 400 ] );
    }

    // 1. Security Check
    if ( ! captaincore_verify_permissions( $site_id ) ) {
        return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
    }

    $site = CaptainCore\Sites::get( $site_id );

    // 2. Resolve Account — the invite ALWAYS lands in the customer account
    // when one exists. Inviting into the owning/agency account instead would
    // grant the new person access to everything that agency manages,
    // including the agency's own sites.
    $account_id = $site->customer_id ? $site->customer_id : $site->account_id;

    // Sender authorization: full or full-billing on ANY account that
    // legitimately grants this site — the owning account, the customer
    // account, or an account the site is shared with. This lets an agency
    // managing a customer site share it without being a member of the
    // customer account, while sites-only tiers still cannot add people.
    $user = new CaptainCore\User;
    if ( ! captaincore_can_share_site( $site ) ) {
        return new WP_Error( 'permission_denied', 'Your access level does not allow sending invites.', [ 'status' => 403 ] );
    }
    if ( ! $user->is_admin() ) {
        // Sharing a site is for bringing OTHER people in. A self-invite turns
        // it into a self-promotion primitive: the sender is vetted against an
        // account that grants the site, but the membership lands in the linked
        // customer account, so inviting your own address is a way to join an
        // account you were never a member of. Account::invite() grants existing
        // users membership synchronously, so there is no acceptance step to
        // catch it later.
        $invitee = get_user_by( 'email', $email );
        if ( $invitee && (int) $invitee->ID === get_current_user_id() ) {
            return new WP_Error( 'permission_denied', 'You cannot invite yourself.', [ 'status' => 403 ] );
        }
    }

    // 3. Perform Invite — constructed pre-authorized: the sender was vetted
    // above but may not be a member of the customer account the invite lands
    // in, and the plain constructor would silently drop the account id.
    // Someone already in the account keeps the level they have. invite()
    // overwrites it, and the sender may not be a member of this account, so
    // sharing must not be a way to change (or demote) an existing member.
    $invitee = get_user_by( 'email', $email );
    if ( $invitee && ( new CaptainCore\AccountUser )->where( [ "user_id" => $invitee->ID, "account_id" => $account_id ] ) ) {
        return [ "message" => "Invitation sent successfully." ];
    }

    $account_obj = new CaptainCore\Account( $account_id, true );
    $account_obj->invite( $email, $level );

    // 4. Return Generic Success Message (Privacy Protection)
    // We ignore the specific return from invite() to prevent user enumeration
    return [ 
        "message" => "Invitation sent successfully." 
    ];
}

function captaincore_site_logs_list_func( $request ) {
	$site_id = $request['id'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$environment = strtolower( (string) $request['environment'] );
	if ( ! CaptainCore\Environments::valid_name( $environment ) || ! CaptainCore\Environments::for_site( $site_id, $environment ) ) {
		return new WP_Error( 'invalid_environment', 'Invalid environment.', [ 'status' => 400 ] );
	}
	$site        = ( new CaptainCore\Sites )->get( $site_id );
	$response    = CaptainCore\Run::CLI( "logs list {$site->site}-$environment" );
	return json_decode( $response );
}

function captaincore_site_logs_fetch_func( $request ) {
	$site_id = $request['id'];
	
	// Get parameters from the POST body
	$params = $request->get_json_params();
	$file   = $params['file'] ?? '';
	$limit  = $params['limit'] ?? '1000'; // Default limit if not provided

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$environment = strtolower( (string) $request['environment'] );
	if ( ! CaptainCore\Environments::valid_name( $environment ) || ! CaptainCore\Environments::for_site( $site_id, $environment ) ) {
		return new WP_Error( 'invalid_environment', 'Invalid environment.', [ 'status' => 400 ] );
	}

	// $file and $limit are interpolated into the CLI command string — constrain
	// them so they can't inject additional arguments/quotes.
	$limit = (int) $limit;
	if ( $file !== '' && ! preg_match( '#^[A-Za-z0-9._/-]+$#', $file ) ) {
		return new WP_Error( 'invalid_file', 'Invalid file name.', [ 'status' => 400 ] );
	}

	$site        = ( new CaptainCore\Sites )->get( $site_id );
	return CaptainCore\Run::CLI( "logs get {$site->site}-$environment --file=\"$file\" --limit=$limit" );
}

function captaincore_site_environments_get_func( $request ) {
	$site_id = $request['id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}
	$site    = new CaptainCore\Site( $site_id );
	return $site->environments();
}

function captaincore_site_audit_coverage_func( $request ) {
	$site_id        = (int) $request['id'];
	$environment_id = (int) $request['environment_id'];
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}

	$environment = ( new CaptainCore\Environments )->get( $environment_id );
	if ( ! $environment || (int) $environment->site_id !== $site_id ) {
		return new WP_Error( 'not_found', 'Environment not found for this site.', [ 'status' => 404 ] );
	}

	$components = CaptainCore\SiteAuditCoverage::components_for_environment( $environment );

	$details = isset( $environment->details ) ? json_decode( $environment->details ) : null;
	$summary = isset( $details->audit_summary ) ? $details->audit_summary : CaptainCore\SiteAuditCoverage::summarize(
		$environment->plugins ?? null,
		$environment->themes  ?? null,
		$details
	);

	return [
		'site_id'        => $site_id,
		'environment_id' => $environment_id,
		'environment'    => $environment->environment ?? '',
		'summary'        => $summary,
		'components'     => $components,
	];
}

function captaincore_site_audit_coverage_findings_func( $request ) {
	$site_id        = (int) $request['id'];
	$environment_id = (int) $request['environment_id'];
	$hash           = strtolower( (string) $request['hash'] );
	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied', [ 'status' => 403 ] );
	}

	$environment = ( new CaptainCore\Environments )->get( $environment_id );
	if ( ! $environment || (int) $environment->site_id !== $site_id ) {
		return new WP_Error( 'not_found', 'Environment not found for this site.', [ 'status' => 404 ] );
	}

	// Confirm the hash is actually present on this environment so customers can only inspect their own components.
	$components = CaptainCore\SiteAuditCoverage::components_for_environment( $environment );
	$matched    = null;
	foreach ( $components as $c ) {
		if ( $c['hash'] === $hash ) {
			$matched = $c;
			break;
		}
	}
	if ( ! $matched ) {
		return new WP_Error( 'not_found', 'That hash is not present on this environment.', [ 'status' => 404 ] );
	}

	$detail = CaptainCore\SiteAuditCoverage::findings_by_hash( $hash );
	if ( ! $detail ) {
		return [
			'hash'         => $hash,
			'slug'         => $matched['slug'],
			'display_name' => $matched['name'],
			'version'      => $matched['version'],
			'status'       => 'unaudited',
			'findings'     => [],
		];
	}

	return $detail;
}

/**
 * Handles Mailgun setup request.
 */
function captaincore_mailgun_setup( WP_REST_Request $request ) {
    $domain_id   = $request->get_param( 'id' );
    $full_domain = $request->get_param( 'domain' );

	$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
	if ( ! $verify ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

    // The sending zone has to sit under the domain that was just verified.
    // Both interfaces send "<subdomain>.<domain name>"; without this the
    // verified id and the domain acted on are unrelated, and the Mailgun zone
    // plus its DNS records would be created against someone else's domain.
    $domain_record = ( new CaptainCore\Domains )->get( $domain_id );
    if ( empty( $domain_record->name ) ) {
        return new WP_Error( 'no_domain', 'Domain not found', [ 'status' => 404 ] );
    }
    $full_domain = strtolower( trim( (string) $full_domain ) );
    $suffix      = '.' . strtolower( $domain_record->name );
    if ( ! preg_match( '/^[a-z0-9.-]+$/', $full_domain )
        || substr( $full_domain, -strlen( $suffix ) ) !== $suffix ) {
        return new WP_Error(
            'invalid_domain',
            'Sending domain must be a subdomain of ' . $domain_record->name . '.',
            [ 'status' => 400 ]
        );
    }

    // 1. Run the setup (this remains the same)
    $setup_result = CaptainCore\Providers\Mailgun::setup( $full_domain );

    // Bail if setup returned a structured error (e.g. account has disabled domains in Mailgun)
    if ( is_object( $setup_result ) && ! empty( $setup_result->error ) ) {
        return new WP_Error( 'mailgun_setup_failed', $setup_result->message, [ 'status' => 400 ] );
    }

    // 2. Fetch the newly created zone using the correct method
    $zone_details = CaptainCore\Remote\Mailgun::get( "v4/domains/$full_domain" );

    // Bail if Mailgun didn't return a domain object (zone wasn't created or fetch failed)
    if ( empty( $zone_details->domain ) ) {
        $error_message = $zone_details->message ?? 'Mailgun zone not available';
        return new WP_Error( 'mailgun_zone_missing', "Mailgun zone for $full_domain: $error_message", [ 'status' => 400 ] );
    }

    // 3. Add details to the domain
    $domain = ( new \CaptainCore\Domains )->get( $domain_id );
    if ( ! $domain ) {
        return new WP_Error( 'domain_not_found', 'Domain not found in CaptainCore.', [ 'status' => 404 ] );
    }

    // Decode existing details or create new object
    $details = empty( $domain->details ) ? (object) [] : json_decode( $domain->details );

    // Add new data to the details object
    $details->mailgun_id   = $zone_details->domain->id;
    $details->mailgun_zone = $zone_details->domain->name;

   \CaptainCore\Domains::update(
        [ 'details' => json_encode( $details ) ],
        [ 'domain_id' => $domain_id ]
    );

    // Re-fetch the updated domain
    $updated_domain = ( new \CaptainCore\Domain( $domain_id ) )->fetch();

    // Return the full domain object along with a success message
    return new WP_REST_Response( 
        [ 
            'success' => true, 
            'message' => 'Mailgun zone created and DNS records are being added.',
            'domain'  => $updated_domain
        ], 
        200 
    );
}

/**
 * Handles fetching Mailgun domain details by CaptainCore domain ID.
 */
function captaincore_get_domain_mailgun_details( WP_REST_Request $request ) {
    $domain_id = $request->get_param( 'id' );

    // Verify user permissions for this domain
    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
    }

    // Get the domain record from the DB
    $domain = ( new \CaptainCore\Domains )->get( $domain_id );
    if ( ! $domain ) {
        return new WP_Error( 'domain_not_found', 'Domain not found in CaptainCore.', [ 'status' => 404 ] );
    }

    // Decode existing details or create new object
    $details = empty( $domain->details ) ? (object) [] : json_decode( $domain->details );

    // Get the Mailgun domain name from details
    $domain_name = $details->mailgun_zone ?? null;

    if ( empty( $domain_name ) ) {
        return new WP_Error( 'mailgun_not_configured', 'Mailgun is not configured for this domain.', [ 'status' => 404 ] );
    }

    // Call the Mailgun API using the existing wrapper
    $response = \CaptainCore\Remote\Mailgun::get( "v4/domains/{$domain_name}", [ 'h:with_dns' => 'true' ] );

    if ( is_wp_error( $response ) || ( isset( $response->message ) && $response->message == "Domain not found" ) ) {
        return new WP_Error( 'mailgun_api_error', 'Domain not found in Mailgun.', [ 'status' => 404, 'details' => $response ] );
    }

    if ( isset( $response->domain ) && $domain->name && $domain_name ) {
        
        // $domain->name is the root domain (e.g., "austinginder.com")
        $root_domain = $domain->name; 
        
        // $domain_name is the mailgun zone (e.g., "mg.austinginder.com")
        $mailgun_zone_name = $domain_name; 

        // Helper function to clean the record name
        $cleanup_record_name = function( $record ) use ( $root_domain ) {
            if ( ! empty( $record->name ) ) { 
                $record->original_name = $record->name;
                $name = rtrim( $record->name, '.' ); // Remove trailing dot

                // Remove the root domain suffix (e.g., ".austinginder.com")
                $suffix = '.' . $root_domain;
                if ( substr( $name, -strlen( $suffix ) ) === $suffix ) {
                    $name = substr( $name, 0, -strlen( $suffix ) );
                }
                
                // Handle the case where the name *was* the root domain
                if ( $name === $root_domain ) {
                     $name = '@'; // Use '@' for root
                }

                $record->name = $name;
            }
            return $record;
        };

        // Apply the cleanup to sending records (which HAVE a 'name' property)
        if ( ! empty( $response->sending_dns_records ) && is_array( $response->sending_dns_records ) ) {
            $response->sending_dns_records = array_map( $cleanup_record_name, $response->sending_dns_records );
        }

        // Manually add the zone name to receiving records (which LACK a 'name' property)
        // BEFORE cleaning them.
        if ( ! empty( $response->receiving_dns_records ) && is_array( $response->receiving_dns_records ) ) {
            foreach( $response->receiving_dns_records as $record ) {
                if ( ! isset( $record->name ) ) {
                    $record->name = $mailgun_zone_name; // Add the missing 'name'
                }
            }
            // Now that they have names, apply the same cleanup
            $response->receiving_dns_records = array_map( $cleanup_record_name, $response->receiving_dns_records );
        }
    }

    // Return the modified domain object
    if ( isset( $response ) ) {
         return new WP_REST_Response( $response, 200 );
    }

    return new WP_Error( 'mailgun_api_error', 'Unexpected response from Mailgun.', [ 'status' => 500, 'details' => $response ] );
}

/**
 * Handles Mailgun deletion request.
 */
function captaincore_mailgun_delete( WP_REST_Request $request ) {
    $domain_id = $request->get_param( 'id' );

    // Verify user permissions for this domain
    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
    }

    $domain = ( new \CaptainCore\Domains )->get( $domain_id );
    if ( ! $domain ) {
        return new WP_Error( 'domain_not_found', 'Domain not found in CaptainCore.', [ 'status' => 404 ] );
    }

    $details = empty( $domain->details ) ? (object) [] : json_decode( $domain->details );

    // Get the Mailgun domain name from details
    $domain_name = $details->mailgun_zone ?? null;

    if ( empty( $domain_name ) ) {
        // Nothing to delete, just return success
        return new WP_REST_Response( [ 'message' => 'No Mailgun zone configured.' ], 200 );
    }

    // Call the Mailgun API to delete the domain
    $response = \CaptainCore\Remote\Mailgun::delete( "v3/domains/{$domain_name}" );

    // Check for errors.
    if ( is_wp_error( $response ) ) {
        // Handle transport-level errors (curl, etc.)
        return new \WP_Error( 'mailgun_api_error', 'Failed to delete domain from Mailgun.', [ 'status' => 500, 'details' => $response ] );
    }

    // Check for API-level errors
    if ( isset( $response->message ) ) {
        // These are acceptable messages from Mailgun that mean "success" or "already done"
        $success_messages = [
            "Domain not found",
            "Domain will be deleted in the background",
            "Domain has been deleted", // The original synchronous success message
        ];

        if ( ! in_array( $response->message, $success_messages ) ) {
            // It's a real error message we don't recognize
            return new \WP_Error( 'mailgun_api_error', 'Failed to delete domain from Mailgun.', [ 'status' => 500, 'details' => $response ] );
        }
    }

    // Deletion was successful, asynchronous, or domain didn't exist, so clear our local data
    unset( $details->mailgun_id );
    unset( $details->mailgun_zone );
    unset( $details->mailgun_smtp_password );

   \CaptainCore\Domains::update(
        [ 'details' => json_encode( $details ) ],
        [ 'domain_id' => $domain_id ]
    );

    // Re-fetch the updated domain to send back (with full data)
    $updated_domain = ( new \CaptainCore\Domain( $domain_id ) )->fetch();

    return new WP_REST_Response( 
        [ 
            'success' => true, 
            'message' => 'Mailgun zone deleted successfully.',
            'domain'  => $updated_domain
        ], 
        200 
    );
}

/**
 * Handles Mailgun deploy request.
 */
function captaincore_mailgun_deploy( WP_REST_Request $request ) {
    $site_id   = $request->get_param( 'site_id' );
    $domain_id = $request->get_param( 'id' );
    $from_name = $request->get_param( 'from_name' );
	$environment_name = $request->get_param( 'environment' );

	$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
	if ( ! $verify ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

    $site_slug = captaincore_mailgun_target_slug( $site_id, $environment_name );
    if ( is_wp_error( $site_slug ) ) {
        return $site_slug;
    }

    // Ensure SMTP password exists, fetch credentials, and run the deploy-mailgun script.
    $result = CaptainCore\Providers\Mailgun::deploy( $domain_id, $site_slug, $from_name );

    if ( is_object( $result ) && ! empty( $result->error ) ) {
        return new WP_Error( 'mailgun_deploy_failed', $result->message, [ 'status' => 400 ] );
    }

    return new WP_REST_Response( [ 'success' => true, 'output' => $result ], 200 );
}

/**
 * Resolve the CLI slug for a site + environment a Mailgun deploy runs against.
 *
 * The domain check a caller makes says nothing about the site, so the site is
 * verified separately - the scripts reconfigure mail delivery on that install.
 * The environment is resolved against the site rather than appending the
 * request string, which would reach the CLI command as-is.
 *
 * @return string|WP_Error
 */
function captaincore_mailgun_target_slug( $site_id, $environment_name = '' ) {
    $site_id = intval( $site_id );
    if ( ! captaincore_verify_permissions( $site_id ) ) {
        return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
    }

    $site = \CaptainCore\Sites::get( $site_id );
    if ( empty( $site->site ) ) {
        return new WP_Error( 'site_not_found', 'Site not found', [ 'status' => 404 ] );
    }

    $site_slug = $site->site;
    if ( $environment_name && strtolower( $environment_name ) != "production" ) {
        $environment_id = ( new CaptainCore\Site( $site_id ) )->fetch_environment_id( $environment_name );
        if ( empty( $environment_id ) ) {
            return new WP_Error( 'invalid_environment', 'Invalid environment.', [ 'status' => 400 ] );
        }
        $environment_row = ( new CaptainCore\Environments )->get( $environment_id );
        $site_slug       = "{$site_slug}-" . strtolower( $environment_row->environment );
    }

    return $site_slug;
}

/**
 * Rotates a domain's Mailgun SMTP password and pushes only the new password to sites.
 *
 * Body: targets = [ { site_id, environment } ], rotate (default true). With
 * rotate=false the stored password is pushed again without minting a new one,
 * which is the retry after a deploy that failed. Every target is checked
 * before Mailgun is touched, since the old password stops working the moment
 * it rotates.
 */
function captaincore_mailgun_rotate( WP_REST_Request $request ) {
    $domain_id = $request->get_param( 'id' );
    $targets   = $request->get_param( 'targets' );
    $rotate    = $request->get_param( 'rotate' );
    $rotate    = $rotate === null ? true : rest_sanitize_boolean( $rotate );

    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
    }

    $domain  = ( new CaptainCore\Domains )->get( $domain_id );
    $details = empty( $domain->details ) ? (object) [] : json_decode( $domain->details );
    if ( empty( $details->mailgun_zone ) ) {
        return new WP_Error( 'mailgun_not_configured', 'Mailgun not configured for this domain.', [ 'status' => 404 ] );
    }

    $slugs = [];
    foreach ( is_array( $targets ) ? $targets : [] as $target ) {
        $slug = captaincore_mailgun_target_slug( $target['site_id'] ?? 0, $target['environment'] ?? '' );
        if ( is_wp_error( $slug ) ) {
            return $slug;
        }
        $slugs[ $slug ] = $slug;
    }
    if ( ! $rotate && empty( $slugs ) ) {
        return new WP_Error( 'targets_required', 'Pick at least one site to deploy the password to.', [ 'status' => 400 ] );
    }

    if ( $rotate ) {
        $rotated = CaptainCore\Providers\Mailgun::rotate_smtp_password( $domain_id );
        if ( ! empty( $rotated->error ) ) {
            return new WP_Error( 'mailgun_rotate_failed', $rotated->message, [ 'status' => 400 ] );
        }
    }

    $results = [];
    foreach ( $slugs as $slug ) {
        $result    = CaptainCore\Providers\Mailgun::deploy_password( $domain_id, $slug );
        $results[] = [
            'site'    => $slug,
            'success' => empty( $result->error ),
            'updated' => $result->updated ?? 0,
            'message' => $result->message ?? '',
            'output'  => $result->output ?? '',
        ];
    }

    $deployed     = array_column( array_filter( $results, fn( $r ) => $r['success'] ), 'site' );
    $account_ids  = array_column( ( new CaptainCore\AccountDomain() )->where( [ "domain_id" => $domain_id ] ), "account_id" );
    $description  = ( $rotate ? "Rotated the Mailgun SMTP password for {$details->mailgun_zone}" : "Redeployed the Mailgun SMTP password for {$details->mailgun_zone}" );
    $description .= $deployed ? " and deployed it to " . implode( ', ', $deployed ) : " without deploying it to a site";
    CaptainCore\ActivityLog::log( $rotate ? 'rotated' : 'deployed', 'domain', $domain_id, $domain->name, $description, [], $account_ids[0] ?? null );

    return new WP_REST_Response( [
        'success' => count( $deployed ) === count( $results ),
        'rotated' => $rotate,
        'zone'    => $details->mailgun_zone,
        'results' => $results,
    ], 200 );
}

function captaincore_domain_mailgun_events_func( $request ) {
    $domain_id = $request['id'];
    $params    = $request->get_query_params();
    
    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
    }

    $domain  = ( new CaptainCore\Domains )->get( $domain_id );
    $details = json_decode( $domain->details );
    
    if ( empty( $details->mailgun_zone ) ) {
        return new WP_Error( 'mailgun_not_configured', 'Mailgun not configured for this domain.', [ 'status' => 404 ] );
    }
    
    $zone = $details->mailgun_zone;

    // If paging URL is provided, use it directly (decoding it first if necessary)
    if ( ! empty( $params['page_url'] ) ) {
        $response = CaptainCore\Remote\Mailgun::page( $zone, $params['page_url'] );
    } else {
        $response = CaptainCore\Remote\Mailgun::get( "v3/$zone/events", $params );
    }

    return $response;
}

/**
 * Stored copy of one sent message (Mailgun keeps these for a few days), for
 * the email log viewer. Only the parts the viewer shows are returned:
 * attachments are listed by name, never downloaded.
 */
function captaincore_domain_mailgun_message_func( $request ) {
    $domain_id = $request['id'];

    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
    }

    $domain  = ( new CaptainCore\Domains )->get( $domain_id );
    $details = json_decode( $domain->details );

    if ( empty( $details->mailgun_zone ) ) {
        return new WP_Error( 'mailgun_not_configured', 'Mailgun not configured for this domain.', [ 'status' => 404 ] );
    }

    return captaincore_mailgun_message_payload( $details->mailgun_zone, (string) $request->get_param( 'url' ) );
}

/** The parts of one stored message the log viewer shows, for a zone. */
function captaincore_mailgun_message_payload( $zone, $url ) {
    $message = CaptainCore\Remote\Mailgun::stored_message( $zone, (string) $url );
    if ( is_wp_error( $message ) ) {
        return $message;
    }

    $headers = [];
    foreach ( (array) ( $message['message-headers'] ?? [] ) as $pair ) {
        if ( is_array( $pair ) && count( $pair ) === 2 ) {
            $headers[] = [ (string) $pair[0], (string) $pair[1] ];
        }
    }
    $attachments = [];
    foreach ( (array) ( $message['attachments'] ?? [] ) as $file ) {
        $attachments[] = [
            'name' => (string) ( $file['name'] ?? $file['filename'] ?? '' ),
            'type' => (string) ( $file['content-type'] ?? '' ),
            'size' => (int) ( $file['size'] ?? 0 ),
        ];
    }

    return [
        'subject'     => (string) ( $message['subject'] ?? $message['Subject'] ?? '' ),
        'from'        => (string) ( $message['from'] ?? $message['From'] ?? '' ),
        'recipients'  => (string) ( $message['recipients'] ?? $message['To'] ?? '' ),
        'html'        => (string) ( $message['body-html'] ?? '' ),
        'text'        => (string) ( $message['body-plain'] ?? '' ),
        'headers'     => $headers,
        'attachments' => $attachments,
    ];
}

/**
 * The Mailgun zone one environment sends through, for the site page's email
 * log. Only offered when the environment's own mail plugin sends through a
 * zone in our account (details.email_route, status anchor) AND the person
 * can open the domain that owns that zone. Site access alone is not enough:
 * the log shows every message the zone sent, so it follows domain access.
 *
 * @return array|WP_Error [ zone, domain_id, domain ]
 */
function captaincore_site_email_log_source( $site_id, $environment ) {
    global $wpdb;
    $site_id = (int) $site_id;
    if ( ! captaincore_verify_permissions( $site_id ) ) {
        return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
    }
    $env = CaptainCore\Environments::for_site( $site_id, (string) $environment );
    if ( ! $env ) {
        return new WP_Error( 'environment_not_found', 'Environment not found.', [ 'status' => 404 ] );
    }
    $details = json_decode( (string) $env->details );
    $route   = $details->email_route ?? null;
    $zone    = strtolower( trim( (string) ( $route->domain ?? '' ) ) );
    if ( ! $route || ( $route->status ?? '' ) !== 'anchor' || $zone === '' ) {
        return new WP_Error( 'email_log_unavailable', 'This environment does not send through Anchor Mailgun, so there is no email log to show.', [ 'status' => 404 ] );
    }
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT domain_id, name FROM {$wpdb->base_prefix}captaincore_domains WHERE LOWER(JSON_UNQUOTE(JSON_EXTRACT(details, '$.mailgun_zone'))) = %s ORDER BY domain_id",
        $zone
    ) );
    if ( empty( $rows ) ) {
        return new WP_Error( 'email_log_unavailable', "The sending domain {$zone} is not linked to a domain here yet.", [ 'status' => 404 ] );
    }
    $domains = new CaptainCore\Domains();
    foreach ( $rows as $row ) {
        if ( $domains->verify( (int) $row->domain_id ) ) {
            return [ 'zone' => $zone, 'domain_id' => (int) $row->domain_id, 'domain' => (string) $row->name ];
        }
    }
    return new WP_Error( 'email_log_no_domain_access', 'The email log for ' . $zone . ' is only shown to people with access to that domain.', [ 'status' => 403 ] );
}

/** Mailgun events for an environment's sending zone (same shape as the domain route). */
function captaincore_site_email_log_events( WP_REST_Request $request ) {
    $p   = $request->get_url_params();
    $src = captaincore_site_email_log_source( $p['id'] ?? 0, $p['environment'] ?? '' );
    if ( is_wp_error( $src ) ) {
        return $src;
    }
    $page_url = (string) $request->get_param( 'page_url' );
    if ( $page_url !== '' ) {
        $res = CaptainCore\Remote\Mailgun::page( $src['zone'], $page_url );
        return ( is_object( $res ) && isset( $res->items ) ) ? $res : new WP_Error( 'invalid_page', 'Not a page of this email log.', [ 'status' => 400 ] );
    }
    $params = [ 'limit' => min( 300, max( 1, (int) ( $request->get_param( 'limit' ) ?: 100 ) ) ) ];
    $event  = (string) $request->get_param( 'event' );
    if ( in_array( $event, [ 'accepted', 'delivered', 'failed', 'rejected', 'complained', 'opened', 'clicked', 'unsubscribed', 'stored' ], true ) ) {
        $params['event'] = $event;
    }
    foreach ( [ 'message-id', 'recipient' ] as $key ) {
        $v = trim( (string) $request->get_param( $key ) );
        if ( $v !== '' ) {
            $params[ $key ] = substr( $v, 0, 300 );
        }
    }
    $res = CaptainCore\Remote\Mailgun::get( "v3/{$src['zone']}/events", $params );
    if ( ! is_object( $res ) || ! isset( $res->items ) || ! is_array( $res->items ) ) {
        return new WP_Error( 'mailgun_unavailable', 'Could not read Mailgun’s log right now.', [ 'status' => 502 ] );
    }
    return $res;
}

/**
 * Normalizes Mailgun sending usage for a zone into a chartable series.
 *
 * Mailgun's stats/total endpoint resolves to hour, day or month and retains 24 months
 * of history, so yearly totals are rolled up locally from the monthly buckets.
 *
 * @param string $zone   Mailgun domain (e.g. mg.example.com). Empty for account-wide totals.
 * @param string $period day|month|year
 */
function captaincore_mailgun_usage( $zone = '', $period = 'day' ) {
    $periods = [
        'day'   => [ 'duration' => '30d', 'resolution' => 'day',   'label' => 'M j' ],
        'month' => [ 'duration' => '12m', 'resolution' => 'month', 'label' => 'M Y' ],
        'year'  => [ 'duration' => '24m', 'resolution' => 'month', 'label' => 'Y' ],
    ];
    if ( ! isset( $periods[ $period ] ) ) {
        $period = 'day';
    }
    $config    = $periods[ $period ];
    $cache_key = 'captaincore_mailgun_usage_' . md5( "$zone|$period" );
    $cached    = get_transient( $cache_key );
    if ( $cached !== false ) {
        return $cached;
    }

    // Mailgun expects the event filter as repeated params, which http_build_query would
    // turn into event[0]=… — so the query is assembled by hand.
    $query    = 'event=accepted&event=delivered&event=failed&' . http_build_query( [
        'duration'   => $config['duration'],
        'resolution' => $config['resolution'],
    ] );
    $endpoint = empty( $zone ) ? "v3/stats/total" : "v3/$zone/stats/total";
    $stats    = CaptainCore\Remote\Mailgun::get( "$endpoint?$query" );

    if ( empty( $stats ) || ! empty( $stats->errors ) || ! isset( $stats->stats ) ) {
        $message = $stats->message ?? ( $stats->errors[0] ?? 'Unable to fetch usage from Mailgun.' );
        return new WP_Error( 'mailgun_usage_error', $message, [ 'status' => 502 ] );
    }

    $series = [];
    foreach ( $stats->stats as $stat ) {
        $time      = strtotime( $stat->time );
        $sent      = (int) ( $stat->accepted->outgoing ?? 0 );
        $received  = (int) ( $stat->accepted->incoming ?? 0 );
        $delivered = (int) ( $stat->delivered->total ?? 0 );
        $failed    = (int) ( $stat->failed->permanent->total ?? 0 ) + (int) ( $stat->failed->temporary->total ?? 0 );

        // Yearly rolls the monthly buckets up into calendar years.
        $key = ( $period == 'year' ) ? gmdate( 'Y', $time ) : $time;
        if ( ! isset( $series[ $key ] ) ) {
            $series[ $key ] = [
                'time'      => ( $period == 'year' ) ? strtotime( gmdate( 'Y-01-01', $time ) . ' UTC' ) : $time,
                'label'     => gmdate( $config['label'], $time ),
                'sent'      => 0,
                'received'  => 0,
                'delivered' => 0,
                'failed'    => 0,
            ];
        }
        $series[ $key ]['sent']      += $sent;
        $series[ $key ]['received']  += $received;
        $series[ $key ]['delivered'] += $delivered;
        $series[ $key ]['failed']    += $failed;
    }
    $series = array_values( $series );

    $totals = [ 'sent' => 0, 'received' => 0, 'delivered' => 0, 'failed' => 0 ];
    foreach ( $series as $bucket ) {
        foreach ( array_keys( $totals ) as $metric ) {
            $totals[ $metric ] += $bucket[ $metric ];
        }
    }
    $totals['delivery_rate'] = $totals['sent'] > 0 ? round( $totals['delivered'] / $totals['sent'] * 100, 1 ) : null;

    $response = [
        'zone'       => $zone,
        'period'     => $period,
        'resolution' => $config['resolution'],
        'start'      => $stats->start ?? '',
        'end'        => $stats->end ?? '',
        'totals'     => $totals,
        'series'     => $series,
    ];

    set_transient( $cache_key, $response, 10 * MINUTE_IN_SECONDS );

    return $response;
}

/**
 * Fetches Mailgun sending usage (outgoing volume) for a domain.
 */
function captaincore_domain_mailgun_usage_func( WP_REST_Request $request ) {
    $domain_id = $request['id'];

    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
    }

    $domain  = ( new CaptainCore\Domains )->get( $domain_id );
    $details = empty( $domain->details ) ? (object) [] : json_decode( $domain->details );

    if ( empty( $details->mailgun_zone ) ) {
        return new WP_Error( 'mailgun_not_configured', 'Mailgun not configured for this domain.', [ 'status' => 404 ] );
    }

    return captaincore_mailgun_usage( $details->mailgun_zone, $request->get_param( 'period' ) );
}

/**
 * Handles Mailgun verification request.
 */
function captaincore_mailgun_verify( WP_REST_Request $request ) {
    $domain_id = $request->get_param( 'id' );
    $verify    = ( new CaptainCore\Domains )->verify( $domain_id );
	if ( ! $verify ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$domain = CaptainCore\Domains::get( $domain_id );
	$details = isset( $domain->details ) ? json_decode( $domain->details ) : (object) [];

	if ( empty( $details->mailgun_zone ) ) {
		return new WP_Error( 'mailgun_zone_missing', 'Mailgun zone not found.', [ 'status' => 404 ] );
	}

    $result = CaptainCore\Remote\Mailgun::put( "v4/domains/{$details->mailgun_zone}/verify" );
    
    if ( is_wp_error( $result ) || ! isset( $result->domain ) ) {
        // Handle potential error from Mailgun
        return new WP_Error( 'mailgun_api_error', 'Failed to verify domain.', [ 'status' => 500, 'details' => $result ] );
    }
    
    return new WP_REST_Response( $result, 200 );
}

/**
 * List Mailgun Suppressions (Bounces, Unsubscribes, Complaints, Allowlist)
 */
function captaincore_domain_mailgun_suppressions_list( WP_REST_Request $request ) {
    $domain_id = $request['id'];
    $type      = $request['type']; // bounces, unsubscribes, complaints, whitelists

    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
    }

    $domain = ( new CaptainCore\Domains )->get( $domain_id );
    $details = json_decode( $domain->details );

    if ( empty( $details->mailgun_zone ) ) {
        return new WP_Error( 'mailgun_not_configured', 'Mailgun not configured for this domain.', [ 'status' => 404 ] );
    }

    $zone = $details->mailgun_zone;
    $endpoint = "";

    // Map internal types to Mailgun API endpoints
    switch ( $type ) {
        case 'bounces':
            $endpoint = "v3/$zone/bounces";
            break;
        case 'unsubscribes':
            $endpoint = "v3/$zone/unsubscribes";
            break;
        case 'complaints':
            $endpoint = "v3/$zone/complaints";
            break;
        case 'whitelists': // "Allowlist" in UI, "whitelists" in API v3
            $endpoint = "v3/$zone/whitelists";
            break;
        default:
            return new WP_Error( 'invalid_type', 'Invalid suppression type.', [ 'status' => 400 ] );
    }

    // Fetch from Mailgun using the wrapper
    $response = CaptainCore\Remote\Mailgun::get( $endpoint, [ 'limit' => 1000 ] );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    return new WP_REST_Response( $response, 200 );
}

/**
 * Delete a specific Mailgun Suppression
 */
function captaincore_domain_mailgun_suppressions_delete( WP_REST_Request $request ) {
    $domain_id = $request['id'];
    $type      = $request['type'];
    $address   = $request->get_param('address');

    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
    }

    $domain = ( new CaptainCore\Domains )->get( $domain_id );
    $details = json_decode( $domain->details );

    if ( empty( $details->mailgun_zone ) ) {
        return new WP_Error( 'mailgun_not_configured', 'Mailgun not configured for this domain.', [ 'status' => 404 ] );
    }

    $zone = $details->mailgun_zone;
    $endpoint = "";

    // Map internal types to Mailgun API endpoints
    switch ( $type ) {
        case 'bounces':
            $endpoint = "v3/$zone/bounces/" . urlencode( $address );
            break;
        case 'unsubscribes':
            $endpoint = "v3/$zone/unsubscribes/" . urlencode( $address );
            break;
        case 'complaints':
            $endpoint = "v3/$zone/complaints/" . urlencode( $address );
            break;
        case 'whitelists':
            $endpoint = "v3/$zone/whitelists/" . urlencode( $address );
            break;
        default:
            return new WP_Error( 'invalid_type', 'Invalid suppression type.', [ 'status' => 400 ] );
    }

    // Execute Delete
    $response = CaptainCore\Remote\Mailgun::delete( $endpoint );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    return new WP_REST_Response( $response, 200 );
}

/**
 * REST API callback to activate a DNS zone for a domain.
 * This re-uses the fetch_remote_id logic which creates a zone if one doesn't exist.
 *
 * @param WP_REST_Request $request The request object.
 * @return WP_REST_Response|WP_Error The response object.
 */
function captaincore_domain_activate_dns_zone_func( WP_REST_Request $request ) {
    $domain_id = $request['id'];

    // Verify user permissions for this domain
    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
    }

    // Check if user is admin - admins can link to existing DNS zones
    $current_user = wp_get_current_user();
    $is_admin = in_array( 'administrator', $current_user->roles );

    $domain = new \CaptainCore\Domain( $domain_id );
    $remote_id = $domain->fetch_remote_id( $is_admin );

    if ( is_array( $remote_id ) && isset( $remote_id["errors"] ) ) {
        return new WP_Error( 'activation_failed', 'Failed to activate DNS zone.', [ 'status' => 500, 'details' => $remote_id["errors"] ] );
    }

    if ( empty( $remote_id ) ) {
        return new WP_Error( 'activation_failed', 'Could not retrieve or create remote ID.', [ 'status' => 500 ] );
    }

    // Refetch the domain to confirm the remote_id is set
    $updated_domain = ( new \CaptainCore\Domains )->get( $domain_id );

    return new WP_REST_Response( [ 'message' => 'DNS zone activated successfully.', 'remote_id' => $updated_domain->remote_id ], 200 );
}

/**
 * REST API callback to delete a DNS zone from Constellix and update local record.
 *
 * @param WP_REST_Request $request The request object.
 * @return WP_REST_Response|WP_Error The response object.
 */
function captaincore_domain_delete_dns_zone_func( WP_REST_Request $request ) {
    $domain_id = $request['id'];

    // Verify user permissions for this domain
    if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
        return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
    }

    $domain = ( new \CaptainCore\Domains )->get( $domain_id );
    if ( ! $domain || empty( $domain->remote_id ) ) {
        return new WP_Error( 'zone_not_found', 'No active DNS zone found for this domain.', [ 'status' => 404 ] );
    }

    // Call Constellix to delete the domain zone
    $response = \CaptainCore\Remote\Constellix::delete( "domains/{$domain->remote_id}" );

    // Check for errors from Constellix
    if ( is_wp_error( $response ) || ( isset( $response->errors ) && ! empty( $response->errors ) ) ) {
        // Even if it's "Domain not found", we'll proceed to clear our local record.
        // But if it's another error, we might want to be cautious.
        if ( ! ( isset( $response->errors ) && strpos( $response->errors[0], 'Domain not found' ) !== false ) ) {
            // Log or handle other potential deletion errors if needed
        }
    }

    // Regardless of remote error (especially if it's "not found"), clear the local remote_id
    \CaptainCore\Domains::update(
        [ 'remote_id' => null ],
        [ 'domain_id' => $domain_id ]
    );

    return new WP_REST_Response( [ 'message' => 'DNS zone deleted successfully.' ], 200 );
}

function captaincore_site_captures_func( $request ) {
	$site_id     = $request['id'];

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	$environment = $request['environment'];
	$site        = new CaptainCore\Site( $site_id );
	return $site->captures( $environment );
}


function captaincore_update_logs_func( $request ) {
	$site_id     = $request->get_param( 'site_id' );
	$environment = $request->get_param( 'environment' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	if ( ! empty( $environment ) ) {
		$results = ( new CaptainCore\Site( $site_id ))->update_logs( $environment );
	return $results;
}

	$results = ( new CaptainCore\Site( $site_id ))->update_logs();
	return $results;
}

function captaincore_quicksaves_func( $request ) {
	$site_id     = $request->get_param( 'site_id' );
	$environment = $request->get_param( 'environment' );

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
	}

	if ( ! empty( $environment ) ) {
	$results = ( new CaptainCore\Site( $site_id ))->quicksaves( $environment );
		return $results;
	}

	$results = ( new CaptainCore\Site( $site_id ))->quicksaves();
	return $results;
}

function captaincore_activity_logs_func( WP_REST_Request $request ) {
	$filters  = [];
	$page     = intval( $request->get_param( 'page' ) ?: 1 );
	$per_page = min( 200, max( 1, intval( $request->get_param( 'per_page' ) ?: 50 ) ) );

	foreach ( [ 'action', 'entity_type', 'user_id', 'date_from', 'date_to' ] as $key ) {
		$val = $request->get_param( $key );
		if ( ! empty( $val ) ) {
			$filters[ $key ] = $val;
		}
	}

	$account_id = $request->get_param( 'account_id' );
	if ( ! empty( $account_id ) ) {
		$filters['account_id'] = intval( $account_id );
	}

	// Non-admin users can only see activity for their own accounts
	if ( ! ( new CaptainCore\User )->is_admin() ) {
		$account_ids = ( new CaptainCore\User )->accounts();
		if ( ! empty( $account_id ) && ! in_array( intval( $account_id ), $account_ids ) ) {
			return new WP_Error( 'forbidden', 'Access denied.', [ 'status' => 403 ] );
		}
		if ( empty( $account_ids ) ) {
			return [ 'items' => [], 'total' => 0, 'page' => $page, 'per_page' => $per_page ];
		}
		if ( empty( $account_id ) ) {
			$filters['account_ids'] = $account_ids;
		}
	}

	return CaptainCore\ActivityLog::fetch( $filters, $per_page, $page );
}

/**
 * Detects whether a REST request comes from an external API consumer
 * (application passwords) vs the Vue frontend (which sends X-WP-Nonce).
 */
function captaincore_is_api_request( $request = null ) {
    if ( $request instanceof WP_REST_Request ) {
        return empty( $request->get_header( 'X-WP-Nonce' ) );
    }
    return empty( $_SERVER['HTTP_X_WP_NONCE'] );
}

/**
 * Checks if a user is logged in for REST API endpoints.
 *
 * @return bool True if the user is logged in, false otherwise.
 */
function captaincore_permission_check() {
    return is_user_logged_in();
}

/**
 * CLI connect endpoint callback — returns everything the CLI needs in one response.
 * Requires admin authentication (WP Application Passwords via Basic Auth).
 */
function captaincore_cli_connect_func( WP_REST_Request $request ) {
	global $wpdb;

	// Pairing in the other direction: the CLI server tells the Manager where to
	// dispatch jobs. Only the admin-authenticated path (application password)
	// may change it; a token-authenticated --sync cannot redirect dispatch.
	$params = $request->get_json_params();
	if ( ! empty( $params['cli_address'] ) && captaincore_admin_permission_check() ) {
		$saved = captaincore_save_cli_address( $params['cli_address'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
	}

	$response = [
		'token'          => captaincore_get_cli_token(),
		'cli_address'    => captaincore_cli_address(),
		'api_url'        => rest_url( 'captaincore/v1/api' ),
		'gui_url'        => home_url(),
		'configurations' => CaptainCore\Configurations::get(),
		'defaults'       => ( new CaptainCore\Defaults )->get(),
	];

	// Bulk-fetch records via direct SQL — select only columns the CLI needs to avoid memory issues
	$response['sites']           = $wpdb->get_results( "SELECT site_id, account_id, customer_id, name, site, provider_id, provider_site_id, provider, token, status, details, screenshot, created_at, updated_at FROM {$wpdb->prefix}captaincore_sites ORDER BY created_at DESC" );
	$response['environments']    = $wpdb->get_results( "SELECT environment_id, site_id, created_at, updated_at, environment, address, username, password, protocol, port, home_directory, database_name, database_username, database_password, offload_enabled, offload_provider, offload_access_key, offload_secret_key, offload_bucket, offload_path, token, php_memory, storage, visits, core, core_verify_checksums, subsite_count, home_url, capture_pages, screenshot, monitor_enabled, updates_enabled, updates_exclude_themes, updates_exclude_plugins FROM {$wpdb->prefix}captaincore_environments ORDER BY created_at DESC" );
	$response['accounts']        = $wpdb->get_results( "SELECT account_id, billing_user_id, name, defaults, plan, metrics, status, created_at, updated_at FROM {$wpdb->prefix}captaincore_accounts ORDER BY created_at DESC" );
	$response['providers']       = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}captaincore_providers ORDER BY created_at DESC" );
	$response['domains']         = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}captaincore_domains ORDER BY created_at DESC" );
	$response['account_site']    = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}captaincore_account_site ORDER BY created_at DESC" );
	$response['account_domain']  = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}captaincore_account_domain ORDER BY created_at DESC" );
	$response['account_user']    = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}captaincore_account_user ORDER BY created_at DESC" );

	return $response;
}

/**
 * Permission check for admin-only API endpoints.
 *
 * @return bool True if the user is logged in and is an admin, false otherwise.
 */
/**
 * Who wrote to a security signal: the agent named in the request (agent=grok-bot,
 * agent=claude) or the default role, plus the authenticated user's login.
 */
function captaincore_signal_author( WP_REST_Request $request, $default = 'user' ) {
	$agent = sanitize_key( (string) $request->get_param( 'agent' ) );
	$user  = wp_get_current_user();
	return substr( ( $agent !== '' ? $agent : $default ) . ':' . ( $user->user_login ?? '' ), 0, 60 );
}

function captaincore_admin_permission_check() {
    if ( ! is_user_logged_in() ) {
        return false;
    }
    return ( new CaptainCore\User )->is_admin();
}

// Read user-session / privilege snapshot history for a site environment (admin only —
// payloads contain admin IPs). Returns newest-first summary rows plus decoded payloads.
function captaincore_session_snapshots_func( WP_REST_Request $request ) {
	$site_id        = (int) $request['id'];
	$environment    = $request['environment'];
	$limit          = ! empty( $request['limit'] ) ? min( 365, max( 1, (int) $request['limit'] ) ) : 90;
	$environment_id = ( new CaptainCore\Site( $site_id ) )->fetch_environment_id( $environment );

	$rows = CaptainCore\SessionSnapshots::where( [
		"site_id"        => $site_id,
		"environment_id" => $environment_id,
	] );

	$rows = array_slice( (array) $rows, 0, $limit );
	foreach ( $rows as $row ) {
		$row->payload   = ! empty( $row->payload ) ? json_decode( $row->payload ) : null;
		$row->anomalies = ! empty( $row->anomalies ) ? json_decode( $row->anomalies ) : [];
	}

	return [ "snapshots" => $rows ];
}

// Fleet-wide feed of snapshots that fired anomalies, newest first (admin only). Default to
// the actionable tiers (high/critical); ?severity= and ?limit= override. Summary columns +
// decoded anomalies only — full session payloads are omitted to keep the feed light.
function captaincore_session_anomalies_func( WP_REST_Request $request ) {
	global $wpdb;
	$table    = $wpdb->prefix . 'captaincore_session_snapshots';
	$ranks    = [ 'low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4 ];
	$min      = ! empty( $request['severity'] ) && isset( $ranks[ $request['severity'] ] ) ? $ranks[ $request['severity'] ] : $ranks['high'];
	$limit    = ! empty( $request['limit'] ) ? min( 500, max( 1, (int) $request['limit'] ) ) : 100;
	$severities = array_keys( array_filter( $ranks, function ( $r ) use ( $min ) { return $r >= $min; } ) );
	$in       = implode( ',', array_fill( 0, count( $severities ), '%s' ) );

	$sql  = "SELECT session_snapshot_id, site_id, environment_id, collected_at, created_at,
				anomaly_count, max_severity, anomalies, injected_caps_count, admin_users,
				admin_unique_ips, admin_sessions
			FROM $table
			WHERE anomaly_count > 0 AND max_severity IN ($in)
			ORDER BY created_at DESC LIMIT %d";
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $severities, [ $limit ] ) ) );

	foreach ( $rows as $row ) {
		$row->anomalies = ! empty( $row->anomalies ) ? json_decode( $row->anomalies ) : [];
		$site           = CaptainCore\Sites::get( $row->site_id );
		$row->site_name = $site->name ?? '';
	}

	return [ "anomalies" => $rows, "count" => count( $rows ) ];
}

add_action( 'rest_api_init', 'captaincore_register_rest_endpoints' );

function captaincore_register_rest_endpoints() {

	// Minn Admin newsletter panel (status + send actions). Same
	// manage_options gate as the meta box's manual-send section.
	register_rest_route( 'captaincore/v1', '/newsletter/(?P<id>[\d]+)', [
		'methods'             => 'GET',
		'callback'            => function ( WP_REST_Request $request ) {
			return captaincore_newsletter_panel_status( (int) $request['id'] );
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/newsletter/(?P<id>[\d]+)/action', [
		'methods'             => 'POST',
		'callback'            => 'captaincore_newsletter_panel_action',
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );

	// The daily malware review: findings waiting for a verdict, and the verdict itself.
	register_rest_route( 'captaincore/v1', '/malware-findings', [
		'methods'             => 'GET',
		'callback'            => function ( WP_REST_Request $request ) {
			$limit   = min( 2000, max( 1, (int) ( $request->get_param( 'limit' ) ?: 500 ) ) );
			$site_id = (int) ( $request->get_param( 'site_id' ) ?: 0 );
			return CaptainCore\MalwareFindings::unreviewed( $limit, $site_id, ! empty( $request->get_param( 'all' ) ) );
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/malware-findings/verdicts', [
		'methods'             => 'POST',
		'callback'            => function ( WP_REST_Request $request ) {
			$items = $request->get_param( 'verdicts' );
			if ( ! is_array( $items ) || ! $items ) {
				return new WP_Error( 'bad_request', 'verdicts must be a non-empty list of {id, verdict, reason}.', [ 'status' => 400 ] );
			}
			if ( count( $items ) > 500 ) {
				return new WP_Error( 'bad_request', 'At most 500 verdicts per request.', [ 'status' => 400 ] );
			}
			return CaptainCore\MalwareFindings::review( $items, captaincore_signal_author( $request, 'review' ), ! empty( $request->get_param( 'digest' ) ) );
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	// Close findings after a cleanup. The verdict is kept (a compromise stays a
	// compromise); the note records what was removed. benign is for false positives.
	register_rest_route( 'captaincore/v1', '/malware-findings/resolve', [
		'methods'             => 'POST',
		'callback'            => function ( WP_REST_Request $request ) {
			$ids        = $request->get_param( 'ids' );
			$resolution = trim( (string) $request->get_param( 'resolution' ) );
			if ( ! is_array( $ids ) || ! $ids || count( $ids ) > 500 ) {
				return new WP_Error( 'bad_request', 'ids must be a list of 1 to 500 finding ids.', [ 'status' => 400 ] );
			}
			if ( strlen( $resolution ) < 25 ) {
				return new WP_Error( 'bad_request', 'resolution must say what was cleaned up (at least 25 characters).', [ 'status' => 400 ] );
			}
			return CaptainCore\MalwareFindings::resolve_findings( $ids, $resolution, captaincore_signal_author( $request, 'review' ) );
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/malware-findings/(?P<id>[\d]+)/verdict', [
		'methods'             => 'POST',
		'callback'            => function ( WP_REST_Request $request ) {
			return CaptainCore\MalwareFindings::set_verdict( (int) $request['id'], $request->get_param( 'verdict' ), $request->get_param( 'reason' ), captaincore_signal_author( $request, 'review' ) );
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );

	// Security signals for agents and the Signals screen. The attention list is what
	// needs someone now; acknowledging takes a finding off it until its verdict changes
	// or it reopens. Every write leaves a note on the finding's follow-up trail.
	register_rest_route( 'captaincore/v1', '/malware-findings/attention', [
		'methods'             => 'GET',
		'callback'            => function ( WP_REST_Request $request ) {
			$limit = min( 500, max( 1, (int) ( $request->get_param( 'limit' ) ?: 200 ) ) );
			$rows  = CaptainCore\MalwareFindings::attention( $limit, ! empty( $request->get_param( 'include_acknowledged' ) ) );
			$notes = [];
			foreach ( CaptainCore\MalwareFindingNotes::for_findings( array_map( function ( $r ) { return $r->malware_finding_id; }, $rows ) ) as $n ) {
				$notes[ $n->malware_finding_id ][] = $n;
			}
			foreach ( $rows as $r ) {
				$r->notes = $notes[ $r->malware_finding_id ] ?? [];
			}
			return [ 'count' => count( $rows ), 'items' => $rows ];
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/malware-findings/acknowledge', [
		'methods'             => 'POST',
		'callback'            => function ( WP_REST_Request $request ) {
			$ids  = $request->get_param( 'ids' );
			$note = trim( (string) $request->get_param( 'note' ) );
			if ( ! is_array( $ids ) || ! $ids || count( $ids ) > 500 ) {
				return new WP_Error( 'bad_request', 'ids must be a list of 1 to 500 finding ids.', [ 'status' => 400 ] );
			}
			if ( strlen( $note ) < 10 ) {
				return new WP_Error( 'bad_request', 'note must say what was done or reported (at least 10 characters).', [ 'status' => 400 ] );
			}
			return CaptainCore\MalwareFindings::acknowledge( $ids, $note, captaincore_signal_author( $request, 'user' ) );
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/malware-findings/search', [
		'methods'             => 'GET',
		'callback'            => function ( WP_REST_Request $request ) {
			$result                    = CaptainCore\MalwareFindings::search( [
				'view'     => (string) ( $request->get_param( 'view' ) ?: 'attention' ),
				'verdict'  => (string) $request->get_param( 'verdict' ),
				'source'   => (string) $request->get_param( 'source' ),
				'site_id'  => (int) $request->get_param( 'site_id' ),
				'search'   => (string) $request->get_param( 'search' ),
				'page'     => (int) $request->get_param( 'page' ),
				'per_page' => (int) $request->get_param( 'per_page' ),
			] );
			$result['counts']['watch'] = CaptainCore\AdminWatches::watching_count();
			$result['emails_enabled'] = CaptainCore\MalwareFindings::security_emails_enabled();
			return $result;
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/malware-findings/(?P<id>[\d]+)', [
		'methods'             => 'GET',
		'callback'            => function ( WP_REST_Request $request ) {
			$rows = CaptainCore\MalwareFindings::rows( [ (int) $request['id'] ] );
			if ( ! $rows ) {
				return new WP_Error( 'not_found', 'No such finding.', [ 'status' => 404 ] );
			}
			$row           = $rows[0];
			$row->home_url = CaptainCore\MalwareFindings::home_url( (int) $row->site_id, $row->environment );
			$row->notes    = CaptainCore\MalwareFindingNotes::for_findings( [ (int) $row->malware_finding_id ] );
			return $row;
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/malware-findings/(?P<id>[\d]+)/notes', [
		'methods'             => 'POST',
		'callback'            => function ( WP_REST_Request $request ) {
			$body = trim( (string) $request->get_param( 'body' ) );
			if ( $body === '' ) {
				return new WP_Error( 'bad_request', 'body is required.', [ 'status' => 400 ] );
			}
			if ( ! CaptainCore\MalwareFindings::rows( [ (int) $request['id'] ] ) ) {
				return new WP_Error( 'not_found', 'No such finding.', [ 'status' => 404 ] );
			}
			CaptainCore\MalwareFindingNotes::add( (int) $request['id'], 'note', $body, captaincore_signal_author( $request, 'user' ) );
			return CaptainCore\MalwareFindingNotes::for_findings( [ (int) $request['id'] ] );
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	// Status page (CaptainCore\StatusPage). Operators run incidents; anyone signed
	// in toggles their own alerts; GET /status is the public feed (it is a public page).
	register_rest_route( 'captaincore/v1', '/status', [
		'methods'             => 'GET',
		'callback'            => function ( WP_REST_Request $request ) {
			return CaptainCore\StatusPage::public_feed( max( 1, (int) $request->get_param( 'page' ) ) );
		},
		'permission_callback' => '__return_true',
	] );
	register_rest_route( 'captaincore/v1', '/me/status-alerts', [
		[
			'methods'             => 'GET',
			'callback'            => function () {
				return [ 'enabled' => CaptainCore\StatusPage::is_subscribed( get_current_user_id() ), 'page_url' => CaptainCore\StatusPage::url() ];
			},
			'permission_callback' => 'captaincore_permission_check',
		],
		[
			'methods'             => 'PUT',
			'callback'            => function ( WP_REST_Request $request ) {
				$user = wp_get_current_user();
				$res  = CaptainCore\StatusPage::set_subscription( $user->user_email, (bool) $request->get_param( 'enabled' ), $user->ID, 'profile' );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				return [ 'enabled' => CaptainCore\StatusPage::is_subscribed( $user->ID ) ];
			},
			'permission_callback' => 'captaincore_permission_check',
		],
	] );
	$status_op = 'captaincore_admin_permission_check';
	register_rest_route( 'captaincore/v1', '/status/incidents', [
		[
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $request ) {
				$limit = min( 200, max( 1, (int) ( $request->get_param( 'limit' ) ?: 50 ) ) );
				return CaptainCore\StatusPage::listing( $limit, max( 0, (int) $request->get_param( 'offset' ) ), trim( (string) $request->get_param( 'search' ) ) );
			},
			'permission_callback' => $status_op,
		],
		[
			'methods'             => 'POST',
			'callback'            => function ( WP_REST_Request $request ) {
				$res = CaptainCore\StatusPage::create( (array) $request->get_json_params(), get_current_user_id() );
				return is_wp_error( $res ) ? $res : CaptainCore\StatusPage::operator_incident( $res, true );
			},
			'permission_callback' => $status_op,
		],
	] );
	register_rest_route( 'captaincore/v1', '/status/incidents/(?P<id>\d+)', [
		[
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $request ) {
				$i = CaptainCore\StatusPage::get( (int) $request['id'] );
				return $i ? CaptainCore\StatusPage::operator_incident( $i, true ) : new WP_Error( 'not_found', 'No such incident.', [ 'status' => 404 ] );
			},
			'permission_callback' => $status_op,
		],
		[
			'methods'             => 'PUT',
			'callback'            => function ( WP_REST_Request $request ) {
				$res = CaptainCore\StatusPage::edit( (int) $request['id'], (array) $request->get_json_params() );
				return is_wp_error( $res ) ? $res : CaptainCore\StatusPage::operator_incident( $res, true );
			},
			'permission_callback' => $status_op,
		],
		[
			'methods'             => 'DELETE',
			'callback'            => function ( WP_REST_Request $request ) {
				return [ 'deleted' => CaptainCore\StatusPage::delete_incident( (int) $request['id'] ) ];
			},
			'permission_callback' => $status_op,
		],
	] );
	register_rest_route( 'captaincore/v1', '/status/incidents/(?P<id>\d+)/updates', [
		'methods'             => 'POST',
		'callback'            => function ( WP_REST_Request $request ) {
			$res = CaptainCore\StatusPage::add_update( (int) $request['id'], (array) $request->get_json_params(), get_current_user_id() );
			return is_wp_error( $res ) ? $res : CaptainCore\StatusPage::operator_incident( $res, true );
		},
		'permission_callback' => $status_op,
	] );
	register_rest_route( 'captaincore/v1', '/status/incidents/(?P<id>\d+)/postmortem', [
		'methods'             => 'PUT',
		'callback'            => function ( WP_REST_Request $request ) {
			$res = CaptainCore\StatusPage::save_postmortem( (int) $request['id'], (string) $request->get_param( 'body' ), (bool) $request->get_param( 'publish' ), (bool) $request->get_param( 'notify' ) );
			return is_wp_error( $res ) ? $res : CaptainCore\StatusPage::operator_incident( $res, true );
		},
		'permission_callback' => $status_op,
	] );
	register_rest_route( 'captaincore/v1', '/status/updates/(?P<id>\d+)', [
		[
			'methods'             => 'PUT',
			'callback'            => function ( WP_REST_Request $request ) {
				$res = CaptainCore\StatusPage::edit_update( (int) $request['id'], (string) $request->get_param( 'body' ) );
				return is_wp_error( $res ) ? $res : [ 'saved' => $res ];
			},
			'permission_callback' => $status_op,
		],
		[
			'methods'             => 'DELETE',
			'callback'            => function ( WP_REST_Request $request ) {
				return [ 'deleted' => CaptainCore\StatusPage::delete_update( (int) $request['id'] ) ];
			},
			'permission_callback' => $status_op,
		],
	] );
	register_rest_route( 'captaincore/v1', '/status/subscribers', [
		'methods'             => 'GET',
		'callback'            => function () {
			return CaptainCore\StatusPage::subscribers();
		},
		'permission_callback' => $status_op,
	] );
	// Uptime outages for agents: open incidents from the CLI's monitor, with the latest
	// auto-recovery attempt, and an acknowledgement so each outage is looked at once.
	register_rest_route( 'captaincore/v1', '/monitor/incidents', [
		'methods'             => 'GET',
		'callback'            => function ( WP_REST_Request $request ) {
			$status = (string) ( $request->get_param( 'status' ) ?: 'open' );
			$limit  = min( 500, max( 1, (int) ( $request->get_param( 'limit' ) ?: 200 ) ) );
			$rows   = CaptainCore\MonitorIncidents::listing( $status, empty( $request->get_param( 'unacknowledged' ) ), $limit );
			return [ 'count' => count( $rows ), 'items' => $rows ];
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/monitor/incidents/acknowledge', [
		'methods'             => 'POST',
		'callback'            => function ( WP_REST_Request $request ) {
			$ids  = $request->get_param( 'ids' );
			$note = trim( (string) $request->get_param( 'note' ) );
			if ( ! is_array( $ids ) || ! $ids || count( $ids ) > 500 ) {
				return new WP_Error( 'bad_request', 'ids must be a list of 1 to 500 incident ids.', [ 'status' => 400 ] );
			}
			if ( strlen( $note ) < 10 ) {
				return new WP_Error( 'bad_request', 'note must say what was found or done (at least 10 characters).', [ 'status' => 400 ] );
			}
			return CaptainCore\MonitorIncidents::acknowledge( $ids, $note, captaincore_signal_author( $request, 'user' ) );
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/admin-watches', [
		'methods'             => 'GET',
		'callback'            => function ( WP_REST_Request $request ) {
			$status = (string) ( $request->get_param( 'status' ) ?: 'watching' );
			$limit  = min( 500, max( 1, (int) ( $request->get_param( 'limit' ) ?: 200 ) ) );
			$rows   = CaptainCore\AdminWatches::listing( $status, rest_sanitize_boolean( $request->get_param( 'due' ) ), $limit );
			return [ 'count' => count( $rows ), 'items' => $rows ];
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/admin-watches/(?P<id>[\d]+)', [
		'methods'             => 'GET',
		'callback'            => function ( WP_REST_Request $request ) {
			$dossier = CaptainCore\AdminWatches::dossier( (int) $request['id'] );
			return $dossier ?: new WP_Error( 'not_found', 'No such watch.', [ 'status' => 404 ] );
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/admin-watches/(?P<id>[\d]+)/review', [
		'methods'             => 'POST',
		'callback'            => function ( WP_REST_Request $request ) {
			$note = trim( (string) $request->get_param( 'note' ) );
			if ( strlen( $note ) < 10 ) {
				return new WP_Error( 'bad_request', 'note must say what was found (at least 10 characters).', [ 'status' => 400 ] );
			}
			return CaptainCore\AdminWatches::review( (int) $request['id'], (string) $request->get_param( 'outcome' ), $note, captaincore_signal_author( $request, 'user' ) );
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );
	register_rest_route( 'captaincore/v1', '/malware-findings/settings', [
		'methods'             => 'POST',
		'callback'            => function ( WP_REST_Request $request ) {
			update_site_option( 'captaincore_security_alert_emails', rest_sanitize_boolean( $request->get_param( 'emails_enabled' ) ) ? 1 : 0 );
			return [ 'emails_enabled' => CaptainCore\MalwareFindings::security_emails_enabled() ];
		},
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
	] );

	register_rest_route( 'captaincore/v1', '/activity-logs', [
		'methods'             => 'GET',
		'callback'            => 'captaincore_activity_logs_func',
		'permission_callback' => function() {
			return is_user_logged_in();
		},
	] );

	register_rest_route( 'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[^/]+)/session-snapshots', [
		'methods'             => 'GET',
		'callback'            => 'captaincore_session_snapshots_func',
		'permission_callback' => 'captaincore_admin_permission_check',
	] );

	register_rest_route( 'captaincore/v1', '/session-anomalies', [
		'methods'             => 'GET',
		'callback'            => 'captaincore_session_anomalies_func',
		'permission_callback' => 'captaincore_admin_permission_check',
	] );

	// Custom endpoint for CaptainCore API
	register_rest_route(
		'captaincore/v1', '/api', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_api_func',
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	// CLI connect endpoint — bootstraps the CLI with all data in one call
	// Accepts either: WordPress admin login (Basic Auth) OR CLI token in JSON body
	register_rest_route( 'captaincore/v1', '/cli/connect', [
		'methods'             => 'POST',
		'callback'            => 'captaincore_cli_connect_func',
		'permission_callback' => function ( WP_REST_Request $request ) {
			// Allow admin login (initial connect via Application Passwords)
			if ( captaincore_admin_permission_check() ) {
				return true;
			}
			// Allow CLI token auth (resync via --sync flag)
			$params = $request->get_json_params();
			// Constant-time, string-only - matching the /api gate. A pass here
			// returns the whole environments table plus the CLI token.
			if ( ! empty( $params['token'] ) && is_string( $params['token'] )
				&& hash_equals( (string) captaincore_get_cli_token(), $params['token'] ) ) {
				return true;
			}
			return false;
		},
		'show_in_index'       => false,
	] );

	register_rest_route(
		'captaincore/v1', '/process-logs/(?P<id>[\d]+)', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_update_log_entry_func',
			'permission_callback' => function (WP_REST_Request $request) {
				$log_update = (object) $request->get_json_params();
				if ( empty( $log_update->websites ) ) {
					return new WP_Error( 'missing_sites', 'Associated sites are required.', [ 'status' => 400 ] );
				}
				$site_ids = array_column( $log_update->websites, 'site_id' );
				if ( ! captaincore_verify_permissions( $site_ids ) ) {
					return false;
				}
				// Check if user is admin or owns the log entry
				$user        = new CaptainCore\User();
				$existing_log = ( new CaptainCore\ProcessLogs )->get( $request['id'] );
				if ( empty( $existing_log ) ) {
					return new WP_Error( 'not_found', 'Log entry not found.', [ 'status' => 404 ] );
				}
				if ( ! $user->is_admin() && $existing_log->user_id != get_current_user_id() ) {
					return new WP_Error( 'permission_denied', 'You can only edit your own log entries.', [ 'status' => 403 ] );
				}
				return true;
			},
		]
	);

	register_rest_route(
		'captaincore/v1', '/process-logs', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_process_logs_list_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-lookup', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_lookup_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/process-logs', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_process_logs_create_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/process-logs/(?P<id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_process_logs_get_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/process-logs/(?P<id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_process_logs_delete_func',
			'permission_callback' => function ( WP_REST_Request $request ) {
				if ( ! is_user_logged_in() ) {
					return false;
				}
				$user         = new CaptainCore\User();
				$existing_log = ( new CaptainCore\ProcessLogs )->get( $request['id'] );
				if ( ! $existing_log ) {
					return new WP_Error( 'not_found', 'Log entry not found.', [ 'status' => 404 ] );
				}
				if ( ! $user->is_admin() && $existing_log->user_id != get_current_user_id() ) {
					return new WP_Error( 'permission_denied', 'You can only delete your own log entries.', [ 'status' => 403 ] );
				}
				return true;
			},
		]
	);

	register_rest_route(
		'captaincore/v1', '/missive', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_missive_func',
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/login', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_login_func',
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/verify-login', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_verify_login_func',
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sessions', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_sessions_list_func',
				'permission_callback' => 'is_user_logged_in',
				'show_in_index'       => false,
			],
			[
				'methods'             => 'DELETE',
				'callback'            => 'captaincore_sessions_destroy_func',
				'permission_callback' => 'is_user_logged_in',
				'show_in_index'       => false,
			],
		]
	);

	register_rest_route(
		'captaincore/v1', '/archive', [
			'methods'             => 'GET',
			'callback'            => function( $request ) {
				if ( ! current_user_can( 'manage_options' ) ) {
					return new WP_Error( 'rest_forbidden', 'Forbidden', [ 'status' => 403 ] );
				}
				// Returns JSON directly from Rclone
				$response = \CaptainCore\Run::CLI( "archive list" );
				return json_decode( $response );
			},
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/archive/store', [
			'methods'             => 'POST',
			'callback'            => function( $request ) {
				if ( ! current_user_can( 'manage_options' ) ) {
					return new WP_Error( 'rest_forbidden', 'Forbidden', [ 'status' => 403 ] );
				}

				$url = trim( $request->get_param( 'url' ) ?? '' );

				if ( empty( $url ) ) {
					return new WP_Error( 'missing_url', 'A URL is required.', [ 'status' => 400 ] );
				}

				if ( ! filter_var( $url, FILTER_VALIDATE_URL ) || ! preg_match( '/\.zip$/i', parse_url( $url, PHP_URL_PATH ) ) ) {
					return new WP_Error( 'invalid_url', 'URL must be a valid .zip file URL.', [ 'status' => 400 ] );
				}

				return \CaptainCore\Run::background_task( "store-snapshot {$url}" );
			},
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/archive/share', [
			'methods'             => 'POST',
			'callback'            => function( $request ) {
				if ( ! current_user_can( 'manage_options' ) ) {
					return new WP_Error( 'rest_forbidden', 'Forbidden', [ 'status' => 403 ] );
				}
				
				$file = (string) $request->get_param( 'file' );

				// $file is interpolated into the CLI command string — constrain
				// it to an archive-path charset so it can't inject extra args.
				if ( $file === '' || ! preg_match( '#^[A-Za-z0-9._/-]+$#', $file ) ) {
					return new WP_Error( 'invalid_file', 'Invalid file name.', [ 'status' => 400 ] );
				}

				// Returns the raw URL string from b2 command
				$response = \CaptainCore\Run::CLI( "archive share $file" );
				return [ 'link' => trim($response ?? '') ];
			},
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/quicksaves', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_quicksaves_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/update-logs', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_update_logs_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/update-logs/(?P<hash_before>[a-zA-Z0-9-]+)_(?P<hash_after>[a-zA-Z0-9-]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_update_logs_get_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/quicksaves/search', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_quicksaves_search_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/quicksaves/(?P<hash>[a-zA-Z0-9-]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_quicksaves_get_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/quicksaves/(?P<hash>[a-zA-Z0-9-]+)/changed', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_quicksaves_changed_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/quicksaves/(?P<hash>[a-zA-Z0-9-]+)/filediff', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_quicksaves_filediff_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/quicksaves/(?P<hash>[a-zA-Z0-9-]+)/rollback', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_quicksaves_rollback_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/quicksaves/(?P<hash>[a-zA-Z0-9-]+)/sandbox-token', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_quicksaves_sandbox_token_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/quicksaves/(?P<hash>[a-zA-Z0-9-]+)/blueprint', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_quicksaves_blueprint_func',
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/quicksaves/(?P<hash>[a-zA-Z0-9-]+)/artifact', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_quicksaves_artifact_func',
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/run/code', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_run_code_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/scripts/schedule', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_schedule_script_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/scripts/(?P<id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_delete_script_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/scripts/(?P<id>[\d]+)', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_update_script_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/site/(?P<id>[\d]+)/analytics', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_analytics_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/site/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/backups', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_backups_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/backups/(?P<backup_id>[a-zA-Z0-9-]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_backups_get_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/site/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/logs-archive', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_logs_archive_list_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/site/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/logs-archive/download', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_logs_archive_get_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/site/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/logs-archive/view', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_logs_archive_view_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
        'captaincore/v1', '/sites/(?P<id>[\d]+)/invite-preview', [
            'methods'             => 'GET',
            'callback'            => 'captaincore_site_invite_preview_func',
            'permission_callback' => 'captaincore_permission_check',
        ]
    );

    register_rest_route(
        'captaincore/v1', '/sites/(?P<id>[\d]+)/invite', [
            'methods'             => 'POST',
            'callback'            => 'captaincore_site_invite_func',
            'permission_callback' => 'captaincore_permission_check',
        ]
    );

	register_rest_route( 'captaincore/v1', '/sites/bulk-tools', [
		'methods'             => 'POST',
		'callback'            => 'captaincore_bulk_tools_func',
		'permission_callback' => 'captaincore_permission_check',
	]);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/logs', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_logs_list_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/logs/fetch', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_logs_fetch_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/environments', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_environments_get_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/environments/(?P<environment_id>[\d]+)/audit-coverage', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_audit_coverage_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/environments/(?P<environment_id>[\d]+)/audit-coverage/(?P<hash>[a-fA-F0-9]{40,64})', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_audit_coverage_findings_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/grant-access', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_grant_access_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/mailgun', [
		'methods'  => 'GET',
		'callback' => 'captaincore_get_domain_mailgun_details',
		'permission_callback' => 'captaincore_permission_check', 
	] );

	register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/mailgun', [
        'methods'  => 'DELETE',
        'callback' => 'captaincore_mailgun_delete',
        'permission_callback' => 'captaincore_permission_check',
    ] );

	register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/mailgun/setup', [
        'methods'  => 'POST',
        'callback' => 'captaincore_mailgun_setup',
        'permission_callback' => 'captaincore_permission_check',
    ] );

    register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/mailgun/verify', [
        'methods'  => 'POST',
        'callback' => 'captaincore_mailgun_verify',
        'permission_callback' => 'captaincore_permission_check',
    ] );

    register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/mailgun/deploy', [
        'methods'  => 'POST',
        'callback' => 'captaincore_mailgun_deploy',
        'permission_callback' => 'captaincore_permission_check',
    ] );

    register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/mailgun/rotate', [
        'methods'  => 'POST',
        'callback' => 'captaincore_mailgun_rotate',
        'permission_callback' => 'captaincore_permission_check',
    ] );

	register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/mailgun/events', [
        'methods'  => 'GET',
        'callback' => 'captaincore_domain_mailgun_events_func',
        'permission_callback' => 'captaincore_permission_check',
    ] );

	register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/mailgun/message', [
        'methods'  => 'GET',
        'callback' => 'captaincore_domain_mailgun_message_func',
        'permission_callback' => 'captaincore_permission_check',
    ] );

	register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/mailgun/usage', [
        'methods'  => 'GET',
        'callback' => 'captaincore_domain_mailgun_usage_func',
        'permission_callback' => 'captaincore_permission_check',
        'args'     => [
            'period' => [
                'default'           => 'day',
                'validate_callback' => function( $value ) { return in_array( $value, [ 'day', 'month', 'year' ] ); },
            ],
        ],
    ] );

	register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/mailgun/suppressions/(?P<type>[a-z]+)', [
        'methods'  => 'GET',
        'callback' => 'captaincore_domain_mailgun_suppressions_list',
        'permission_callback' => 'captaincore_permission_check',
    ] );

    register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/mailgun/suppressions/(?P<type>[a-z]+)', [
        'methods'  => 'DELETE',
        'callback' => 'captaincore_domain_mailgun_suppressions_delete',
        'permission_callback' => 'captaincore_permission_check',
        'args'     => [
            'address' => [ 'required' => true ]
        ]
    ] );

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/sync/data', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_sync_data_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/captures/new', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_captures_new_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/monitor', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_environment_monitor_update_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/performance-monitor', [
			[
				'methods'             => 'POST',
				'callback'            => 'captaincore_site_environment_performance_monitor_toggle_func',
				'permission_callback' => 'captaincore_permission_check',
				'show_in_index'       => false,
			],
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_site_environment_performance_monitor_fetch_func',
				'permission_callback' => 'captaincore_permission_check',
				'show_in_index'       => false,
			],
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/captures', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_captures_update_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/backup', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_backup_update_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_update_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_site_delete_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/remote-sync', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_remote_sync_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/site/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/captures', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_captures_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	// Custom endpoint for CaptainCore site/<id>/snapshots
	register_rest_route(
		'captaincore/v1', '/site/(?P<id>[\d]+)/snapshots', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_snapshots_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	// Custom endpoint for CaptainCore site
	register_rest_route(
		'captaincore/v1', '/site/(?P<id>[\d]+)/snapshots/(?P<snapshot_id>[\d]+)-(?P<token>[a-zA-Z0-9-]+)/(?P<snapshot_name>[a-zA-Z0-9-]+(?:\.zip)?)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_snapshot_download_func',
			'permission_callback' => '__return_true', // Public endpoint
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites', [
			'methods'             => 'POST',
			'callback'            => function (WP_REST_Request $request) {
				return ( new CaptainCore\Site )->create( $request["site"] );
			},
			// Connect manually / new-site creation assigns sites to accounts —
			// operator only. Customers create sites via the request flow.
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<site>[a-zA-Z0-9-]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	// Custom endpoint for CaptainCore site
	register_rest_route(
		'captaincore/v1', '/sites/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_sites_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/phpmyadmin', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_phpmyadmin_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/magiclogin', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_magiclogin_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<site_id>[\d]+)/environments/(?P<environment_id>[\d]+)/push-targets', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_get_push_targets_func',
			'permission_callback' => 'captaincore_permission_check',
			'args'                => [
				'site_id' => [
					'validate_callback' => function($param, $request, $key) {
						return is_numeric($param);
					}
				],
				'environment_id' => [
					'validate_callback' => function($param, $request, $key) {
						return is_numeric($param);
					}
				],
			],
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/environments/push', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_push_environment_func',
			'permission_callback' => 'captaincore_permission_check',
			 'args'                => [
				'source_environment_id' => [ 'required' => true, 'type' => 'integer' ],
				'target_environment_id' => [ 'required' => true, 'type' => 'integer' ],
			],
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/magiclogin/(?P<user_id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_magiclogin_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	// Generic Domain Management (Replaces old Kinsta-specific routes)
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/domains', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_domains_get_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/domains', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_domain_add_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/domains', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_site_domain_delete_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/domains/primary', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_site_domain_primary_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/domains/verify', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_domain_verify_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_provider_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_provider_new_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers/(?P<id>[\d]+)', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_provider_update_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers/(?P<id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_provider_delete_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers/(?P<id>[\d]+)/verify', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_provider_verify_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers/(?P<provider>[a-zA-Z0-9-]+)/themes', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_provider_themes_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/providers/(?P<provider>[a-zA-Z0-9-]+)/plugins', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_provider_plugins_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/providers/(?P<provider>[a-zA-Z0-9-]+)/theme/(?P<id>[a-zA-Z0-9-]+)/download', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_provider_theme_download_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/providers/(?P<provider>[a-zA-Z0-9-]+)/plugin/(?P<id>[a-zA-Z0-9-]+)/download', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_provider_plugin_download_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers/(?P<id>[\d]+)/remote-sites', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_provider_remote_sites_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers/(?P<id>[\d]+)/import', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_provider_import_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers/(?P<provider>[a-zA-Z0-9-]+)/new-site', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_provider_new_site_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers/(?P<provider>[a-zA-Z0-9-]+)/deploy-to-staging', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_provider_deploy_to_staging_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers/(?P<provider>[a-zA-Z0-9-]+)/deploy-to-production', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_provider_deploy_to_production_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/providers/(?P<provider>[a-zA-Z0-9-]+)/swap-environments', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_provider_swap_environments_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/provider-actions/check', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_provider_actions_check_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/provider-actions/(?P<id>[\d]+)/run', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_provider_actions_run_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/provider-actions/(?P<id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_provider_action_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/provider-actions', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_provider_actions_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/environments', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_environments_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/me/', [
			'methods'             => 'GET',
			'callback'            => function (WP_REST_Request $request) {
				return ( new CaptainCore\User )->fetch();
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
        'captaincore/v1', '/me/pins', [
            'methods'             => 'POST',
            'callback'            => 'captaincore_me_update_pins_func',
            'permission_callback' => 'captaincore_permission_check',
        ]
    );

	register_rest_route(
		'captaincore/v1', '/me/tfa_activate', [
			'methods'             => 'POST',
			'callback'            => function (WP_REST_Request $request) {
				return ( new CaptainCore\User )->tfa_activate();
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/me/tfa_validate', [
			'methods'             => 'POST',
			'callback'            => function (WP_REST_Request $request) {
				return ( new CaptainCore\User )->tfa_activate_verify( $request['token'] );
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/me/tfa_deactivate', [
			'methods'             => 'POST',
			'callback'            => function (WP_REST_Request $request) {
				return ( new CaptainCore\User )->tfa_deactivate();
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/me/email-subscriber', [
			'methods'             => 'POST',
			'callback'            => function (WP_REST_Request $request) {
				$user    = wp_get_current_user();
				$enabled = $request->get_param( 'enabled' );
				
				if ( $enabled ) {
					$user->add_role( 'email_subscriber' );
					return [ 'success' => true, 'message' => 'You will now receive blog post notifications.' ];
				} else {
					$user->remove_role( 'email_subscriber' );
					return [ 'success' => true, 'message' => 'You will no longer receive blog post notifications.' ];
				}
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	// Per-user interface preference: when set, Router::load_template serves
	// the legacy dashboard (core-legacy.php) for this user. ?ui=v3 / ?ui=legacy
	// still override per request. Toggles live on both dashboards' profiles.
	register_rest_route(
		'captaincore/v1', '/me/legacy-ui', [
			'methods'             => 'POST',
			'callback'            => function ( WP_REST_Request $request ) {
				$enabled = ! empty( $request['enabled'] );
				if ( $enabled ) {
					update_user_meta( get_current_user_id(), 'captaincore_legacy_ui', 1 );
				} else {
					delete_user_meta( get_current_user_id(), 'captaincore_legacy_ui' );
				}
				return [ 'legacy_ui' => $enabled ];
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/me/application-password', [
			'methods'             => 'POST',
			'callback'            => function ( WP_REST_Request $request ) {
				return ( new CaptainCore\User )->create_application_password();
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	// Claude connector: the MCP endpoint and its OAuth token + client
	// registration (app/Mcp.php, app/McpAuth.php). Each authenticates itself:
	// the endpoint takes a connector bearer token, the OAuth routes are public.
	register_rest_route(
		'captaincore/v1', '/mcp', [
			'methods'             => [ 'GET', 'POST', 'DELETE' ],
			'callback'            => [ 'CaptainCore\Mcp', 'handle' ],
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/oauth/token', [
			'methods'             => 'POST',
			'callback'            => [ 'CaptainCore\McpAuth', 'token' ],
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/oauth/register', [
			'methods'             => 'POST',
			'callback'            => [ 'CaptainCore\McpAuth', 'register' ],
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	// Plural routes: full per-user password management (new-UI Profile card).
	// The singular fixed-name routes above stay for the legacy dashboard.
	register_rest_route(
		'captaincore/v1', '/me/application-passwords', [
			'methods'             => 'GET',
			'callback'            => function () {
				return ( new CaptainCore\User )->list_application_passwords();
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/me/application-passwords', [
			'methods'             => 'POST',
			'callback'            => function ( WP_REST_Request $request ) {
				$result = ( new CaptainCore\User )->create_named_application_password( (string) $request->get_param( 'name' ) );
				if ( is_wp_error( $result ) ) {
					return new WP_REST_Response( [ 'error' => $result->get_error_message() ], 400 );
				}
				return $result;
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/me/application-passwords/(?P<uuid>[a-fA-F0-9-]+)', [
			'methods'             => 'DELETE',
			'callback'            => function ( WP_REST_Request $request ) {
				$result = ( new CaptainCore\User )->revoke_application_password( $request['uuid'] );
				if ( is_wp_error( $result ) ) {
					return new WP_REST_Response( [ 'error' => $result->get_error_message() ], 400 );
				}
				return $result;
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/me/application-password', [
			'methods'             => 'DELETE',
			'callback'            => function ( WP_REST_Request $request ) {
				$result = ( new CaptainCore\User )->delete_application_password();
				if ( is_wp_error( $result ) ) {
					return new WP_REST_Response( [ 'error' => $result->get_error_message() ], 400 );
				}
				return $result;
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/me/api-docs', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $request ) {
				$file = plugin_dir_path( __FILE__ ) . 'api-docs.md';
				if ( ! file_exists( $file ) ) {
					return new WP_Error( 'not_found', 'API docs not found.', [ 'status' => 404 ] );
				}
				$markdown = file_get_contents( $file );
				$markdown = str_replace( '{your-site}', wp_parse_url( home_url(), PHP_URL_HOST ), $markdown );
				$format   = $request->get_param( 'format' );
				if ( $format === 'html' ) {
					// Trusted: this file ships inside the plugin and uses HTML.
					return [ 'html' => captaincore_markdown( $markdown, false, true ) ];
				}
				// Raw markdown download
				header( 'Content-Type: text/markdown; charset=UTF-8' );
				header( 'Content-Disposition: attachment; filename="captaincore-api-docs.md"' );
				echo $markdown;
				exit;
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/me/application-password/rotate', [
			'methods'             => 'POST',
			'callback'            => function ( WP_REST_Request $request ) {
				$result = ( new CaptainCore\User )->rotate_application_password();
				if ( is_wp_error( $result ) ) {
					return new WP_REST_Response( [ 'error' => $result->get_error_message() ], 400 );
				}
				return $result;
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/filters/sites', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_filters_sites_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-filters', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_filters_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/filters/(?P<name>[a-zA-Z0-9-,|_%]+)/versions/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_filter_versions_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/filters/(?P<name>[a-zA-Z0-9-,|_%]+)/statuses/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_filter_statuses_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/filters/(?P<name>[a-zA-Z0-9-,+_%)]+)/sites/versions=(?:(?P<versions>[a-zA-Z0-9-,+\.|]+))?/statuses=(?:(?P<statuses>[a-zA-Z0-9-,+\.|]+))?', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_filter_sites_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/dns/(?P<id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_dns_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	// Endpoint to create a new DNS record for a domain
    register_rest_route( 'captaincore/v1', '/dns/(?P<id>[\d]+)/records', [
        'methods'             => 'POST',
        'callback'            => 'captaincore_create_dns_record',
        'permission_callback' => function( $request ) {
			$domain_id = $request['id'];
			$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
			if ( ! $verify ) {
				return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
			}
			return true;
        },
        'args'                => [
            'type'   => [ 'required' => true, 'type' => 'string' ],
            'name'   => [ 'required' => true, 'type' => 'string' ],
            'value'  => [ 'required' => true ],
            'ttl'    => [ 'required' => true, 'type' => 'integer', 'default' => 3600 ],
        ],
    ] );

    // Endpoint to update an existing DNS record
    register_rest_route( 'captaincore/v1', '/dns/(?P<id>[\d]+)/records/(?P<record_id>[\d]+)', [
        'methods'             => 'PUT',
        'callback'            => 'captaincore_update_dns_record',
        'permission_callback' => function( $request ) {
            $domain_id = $request['id'];
			$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
			if ( ! $verify ) {
				return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
			}
			return true;
        },
        'args'                => [
            'type'   => [ 'required' => true, 'type' => 'string' ],
            'name'   => [ 'required' => true, 'type' => 'string' ],
            'value'  => [ 'required' => true ],
            'ttl'    => [ 'required' => true, 'type' => 'integer' ],
        ],
    ] );

    // Endpoint to delete a DNS record
    register_rest_route( 'captaincore/v1', '/dns/(?P<id>[\d]+)/records/(?P<record_id>[\d]+)', [
        'methods'             => 'DELETE',
        'callback'            => 'captaincore_delete_dns_record',
        'permission_callback' => function( $request ) {
            $domain_id = $request['id'];
			$verify    = ( new CaptainCore\Domains )->verify( $domain_id );
			if ( ! $verify ) {
				return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
			}
			return true;
        },
    ] );

	// The Route 53 replica of a domain's zone, in the Constellix record shape
	// so the same DNS editor drives it (app/DnsReplica.php, editor bridge).
	// Operators only while the replica is in testing.
	register_rest_route( 'captaincore/v1', '/dns/(?P<id>[\d]+)/route53', [
		'methods'             => 'GET',
		'callback'            => 'captaincore_dns_route53_func',
		'permission_callback' => 'captaincore_admin_permission_check',
		'show_in_index'       => false,
	] );
	register_rest_route( 'captaincore/v1', '/dns/(?P<id>[\d]+)/route53/sync', [
		'methods'             => 'POST',
		'callback'            => 'captaincore_dns_route53_sync_func',
		'permission_callback' => 'captaincore_admin_permission_check',
		'show_in_index'       => false,
	] );
	register_rest_route( 'captaincore/v1', '/dns/(?P<id>[\d]+)/route53/records', [
		'methods'             => 'POST',
		'callback'            => 'captaincore_dns_route53_record_func',
		'permission_callback' => 'captaincore_admin_permission_check',
		'show_in_index'       => false,
	] );
	register_rest_route( 'captaincore/v1', '/dns/(?P<id>[\d]+)/route53/records/(?P<record_id>[A-Za-z0-9_-]+)', [
		'methods'             => 'PUT, DELETE',
		'callback'            => 'captaincore_dns_route53_record_func',
		'permission_callback' => 'captaincore_admin_permission_check',
		'show_in_index'       => false,
	] );

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_domain_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/contacts', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_domain_update_contacts_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/nameservers', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_domain_update_nameservers_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/lock_(?P<status>[a-zA-Z0-9-,|_%]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_domain_lock_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/privacy_(?P<status>[a-zA-Z0-9-,|_%]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_domain_privacy_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/auth_code', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_domain_auth_code_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/update-site-link', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_domain_update_site_link_func',
			'permission_callback' => 'captaincore_permission_check',
			'args'                => [
				'id' => [
					'validate_callback' => function($param) { return is_numeric($param); }
				],
				'site_id' => [
					'required' => true,
					'validate_callback' => function($param) { return is_numeric($param); }
				],
			],
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/activate-forward-email', [
			'methods'             => 'POST',
			'callback'            => function( WP_REST_Request $request ) {
				$domain_id = $request['id'];
				if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
					return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
				}
				// Get 'overwrite_mx' param from the request body
				$params = $request->get_json_params();
				$overwrite_mx = $params['overwrite_mx'] ?? false;
				
				return ( new CaptainCore\Domain( $domain_id ) )->activate_email_forwarding( $overwrite_mx );
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/email-forwards', [
			'methods'             => 'GET',
			'callback'            => function( WP_REST_Request $request ) {
				$domain_id = $request['id'];
				if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
					return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
				}
				return ( new CaptainCore\Domain( $domain_id ) )->get_email_forwards();
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/email-forwards', [
			'methods'             => 'POST',
			'callback'            => function( WP_REST_Request $request ) {
				$domain_id = $request['id'];
				if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
					return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
				}
				$alias_input = $request->get_json_params();
				return ( new CaptainCore\Domain( $domain_id ) )->add_email_forward( $alias_input );
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/email-forwards/(?P<alias_id>[a-zA-Z0-9-]+)', [
			'methods'             => 'PUT',
			'callback'            => function( WP_REST_Request $request ) {
				$domain_id = $request['id'];
				$alias_id  = $request['alias_id'];
				if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
					return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
				}
				$alias_input = $request->get_json_params();
				return ( new CaptainCore\Domain( $domain_id ) )->update_email_forward( $alias_id, $alias_input );
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/email-forwards/(?P<alias_id>[a-zA-Z0-9-]+)', [
			'methods'             => 'DELETE',
			'callback'            => function( WP_REST_Request $request ) {
				$domain_id = $request['id'];
				$alias_id  = $request['alias_id'];
				if ( ! ( new CaptainCore\Domains )->verify( $domain_id ) ) {
					return new WP_Error( 'token_invalid', 'Invalid Token', [ 'status' => 403 ] );
				}
				return ( new CaptainCore\Domain( $domain_id ) )->delete_email_forward( $alias_id );
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	
	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/email-forwarding/status', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_domain_email_forwarding_status_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/email-forwarding/logs', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_domain_email_forwarding_logs_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/domain/(?P<id>[\d]+)/email-forwarding', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_domain_email_forwarding_delete_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/recipes/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_recipes_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/recipes/(?P<id>[a-zA-Z0-9-]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_recipes_delete_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/recipes', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_recipes_create_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/recipes/(?P<id>[\d]+)', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_recipes_update_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/running/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_running_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/progress/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_progress_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/progress/(?P<pid>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_progress_kill_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/progress/(?P<pid>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_progress_detail_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);

	// Custom endpoint for recipes
	register_rest_route(
		'captaincore/v1', '/core-update-runs', [
			'methods'             => 'GET',
			'callback'            => [ 'CaptainCore\\CoreUpdateRun', 'rest_list' ],
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/core-update-runs/(?P<id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => [ 'CaptainCore\\CoreUpdateRun', 'rest_get' ],
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/core-update-runs/(?P<id>[\d]+)/results', [
			'methods'             => 'GET',
			'callback'            => [ 'CaptainCore\\CoreUpdateRun', 'rest_results' ],
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/core-update-runs/(?P<id>[\d]+)/groups', [
			'methods'             => 'GET',
			'callback'            => [ 'CaptainCore\\CoreUpdateRun', 'rest_groups' ],
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/core-update-results/(?P<result_id>[\d]+)', [
			'methods'             => 'PUT',
			'callback'            => [ 'CaptainCore\\CoreUpdateRun', 'rest_update_result' ],
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/processes/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_processes_func',
			// Internal ops handbook — never customer-facing.
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/processes', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_processes_create_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/processes/(?P<id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_processes_get_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/processes/(?P<id>[\d]+)/raw', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_processes_get_raw_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/processes/(?P<id>[\d]+)', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_processes_update_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	// Custom endpoint for domains
	register_rest_route(
		'captaincore/v1', '/domains/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_domains_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/domains/(?P<id>[\d]+)/zone', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_domain_zone_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/domains/import', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_domain_zone_import_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

    register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/activate-dns-zone', [
        'methods'             => 'POST',
        'callback'            => 'captaincore_domain_activate_dns_zone_func',
        'permission_callback' => 'captaincore_permission_check',
    ] );

    register_rest_route( 'captaincore/v1', '/domain/(?P<id>[\d]+)/dns-zone', [
        'methods'             => 'DELETE',
        'callback'            => 'captaincore_domain_delete_dns_zone_func',
        'permission_callback' => 'captaincore_permission_check',
    ] );

	register_rest_route(
		'captaincore/v1', '/users/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_users_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/users/(?P<id>[\d]+)/accounts', [
			'methods'             => "GET",
			'callback'            => function( WP_REST_Request $request ) {
				$user     = new CaptainCore\User;
				if ( ! $user->is_admin() ) {
					return new WP_REST_Response( [], 403 );
				}

				$user_id = (int) $request->get_param( 'id' );

				if ( empty( $user_id ) ) {
					return new WP_Error( 'no_user_id', 'Invalid user ID.', [ 'status' => 404 ] );
				}

				$user = ( new CaptainCore\User( $user_id, true ) )->fetch();
				$account_ids = $user["account_ids"];

				return new WP_REST_Response( $account_ids, 200 );
			},
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/users', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_users_create_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/users/(?P<id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_users_get_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/users/(?P<id>[\d]+)', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_users_update_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/users/(?P<id>[\d]+)/welcome', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_users_welcome_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/me/profile', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_me_profile_update_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/invites', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_invites_get_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/invites/accept', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_invites_accept_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/accounts/(?P<id>[\d]+)/users/(?P<user_id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_accounts_remove_user_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/accounts/(?P<id>[\d]+)/users/(?P<user_id>[\d]+)/level', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_accounts_update_user_level_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/invoices/(?P<id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_invoices_get_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/invoices/(?P<id>[\d]+)/pdf', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_invoices_pdf_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/invoices/(?P<id>[\d]+)/refunds', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_invoices_refund_create_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/invoices/(?P<id>[\d]+)/refunds/(?P<refund_id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_invoices_refund_delete_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	// Custom endpoint for CaptainCore accounts
	register_rest_route(
		'captaincore/v1', '/accounts/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_accounts_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/accounts/', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_accounts_create_func',
			// Creating accounts is operator-only; customers join accounts via
			// invites, and new-customer accounts ride the site-request flow.
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/accounts/(?P<id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_accounts_get_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/accounts/(?P<id>[\d]+)/defaults', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_accounts_defaults_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/accounts/(?P<id>[\d]+)/invites', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_accounts_invite_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/accounts/(?P<id>[\d]+)/invites/(?P<invite_id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_accounts_invite_delete_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/domains', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_domains_create_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/domains/(?P<id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_domains_delete_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/pay-invoice', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_billing_pay_invoice_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/payment-methods/(?P<id>[a-zA-Z0-9_]+)/primary', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_billing_set_primary_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/payment-methods', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_billing_add_payment_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/payment-methods/(?P<id>[a-zA-Z0-9_]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_billing_delete_payment_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/cancel-plan', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_billing_cancel_plan_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/request-plan-changes', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_billing_request_plan_changes_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/update', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_billing_update_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-requests', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_requests_create_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	// CaptainCore Chat (app/Chat.php). Every route needs a signed-in user;
	// Chat decides what each user may see (customers: their own threads,
	// never internal rows; operators: everything).
	register_rest_route(
		'captaincore/v1', '/chat/token', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_chat_token_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/conversations', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_chat_conversations_func',
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'POST',
				'callback'            => 'captaincore_chat_create_func',
				'permission_callback' => 'captaincore_permission_check',
			],
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/conversations/(?P<id>[\d]+)', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_chat_conversation_func',
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'PATCH',
				'callback'            => 'captaincore_chat_update_func',
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => function ( WP_REST_Request $r ) { return CaptainCore\Chat::delete_conversation( get_current_user_id(), (int) $r['id'] ); },
				'permission_callback' => 'captaincore_admin_permission_check',
			],
		]
	);

	// A copy of the conversation as a file (ChatExport): ?format=html|md&tz=.
	register_rest_route(
		'captaincore/v1', '/chat/conversations/(?P<id>[\d]+)/export', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $r ) {
				return CaptainCore\ChatExport::send( get_current_user_id(), (int) $r['id'], (string) $r->get_param( 'format' ), (string) $r->get_param( 'tz' ) );
			},
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/conversations/(?P<id>[\d]+)/logs', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_chat_logs_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/conversations/(?P<id>[\d]+)/draft', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_chat_draft_func',
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => 'captaincore_chat_draft_save_func',
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => 'captaincore_chat_draft_delete_func',
				'permission_callback' => 'captaincore_permission_check',
			],
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/conversations/(?P<id>[\d]+)/draft/attachments', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_chat_draft_attachments_add_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/conversations/(?P<id>[\d]+)/draft/attachments/(?P<attachment_id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_chat_draft_attachment_delete_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	// Others on a conversation: Cc'd on the emails, and teammates (people
	// with a login) who see it in the Manager (ChatNotify::set_participant).
	// { email | user_id, status: active|removed, name }. Operators add
	// anyone; the customer adds a teammate from /teammates and removes
	// anyone added; a teammate may only remove themselves.
	register_rest_route(
		'captaincore/v1', '/chat/conversations/(?P<id>[\d]+)/participants', [
			'methods'             => 'POST',
			'callback'            => function ( WP_REST_Request $request ) {
				return CaptainCore\ChatNotify::set_participant( get_current_user_id(), (int) $request['id'], (array) $request->get_json_params() );
			},
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	// Kinsta's own backups of an environment (the Backups page in MyKinsta),
	// for anyone who can reach the site: list, make a manual one, delete a
	// manual one, restore one. Ids come from the URL only.
	$kinsta_backup_site = function ( WP_REST_Request $request ) {
		$p = $request->get_url_params();
		return captaincore_verify_permissions( (int) ( $p['id'] ?? 0 ) ) ? $p : new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	};
	// MyKinsta access to a site (KinstaAccess). The site id comes from the URL
	// only, so a body cannot name another site.
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/kinsta-access', [
			[
				'methods'             => 'GET',
				'callback'            => function ( WP_REST_Request $request ) {
					return CaptainCore\KinstaAccess::people( $request->get_url_params()['id'] ?? 0 );
				},
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'POST',
				'callback'            => function ( WP_REST_Request $request ) {
					return CaptainCore\KinstaAccess::invite( $request->get_url_params()['id'] ?? 0, $request->get_param( 'email' ), $request->get_param( 'role' ) );
				},
				'permission_callback' => 'captaincore_permission_check',
			],
			'show_in_index' => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/kinsta-access/remove', [
			'methods'             => 'POST',
			'callback'            => function ( WP_REST_Request $request ) {
				return CaptainCore\KinstaAccess::request_removal( $request->get_url_params()['id'] ?? 0, $request->get_param( 'email' ) );
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	// Site page email log: the environment's Anchor Mailgun zone, gated by
	// access to the domain that owns it (captaincore_site_email_log_source).
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/email-logs', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $request ) {
				$p = $request->get_url_params();
				return captaincore_site_email_log_source( $p['id'] ?? 0, $p['environment'] ?? '' );
			},
			'permission_callback' => 'captaincore_permission_check',
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/email-logs/events', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_email_log_events',
			'permission_callback' => 'captaincore_permission_check',
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/email-logs/message', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $request ) {
				$p   = $request->get_url_params();
				$src = captaincore_site_email_log_source( $p['id'] ?? 0, $p['environment'] ?? '' );
				return is_wp_error( $src ) ? $src : captaincore_mailgun_message_payload( $src['zone'], (string) $request->get_param( 'url' ) );
			},
			'permission_callback' => 'captaincore_permission_check',
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/kinsta-backups', [
			[
				'methods'             => 'GET',
				'callback'            => function ( WP_REST_Request $request ) use ( $kinsta_backup_site ) {
					$p = $kinsta_backup_site( $request );
					return is_wp_error( $p ) ? $p : CaptainCore\Providers\Kinsta::backups( (int) $p['id'], (string) $p['environment'] );
				},
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'POST',
				'callback'            => function ( WP_REST_Request $request ) use ( $kinsta_backup_site ) {
					$p = $kinsta_backup_site( $request );
					if ( is_wp_error( $p ) ) {
						return $p;
					}
					$r = CaptainCore\Providers\Kinsta::create_backup( (int) $p['id'], (string) $p['environment'], (string) ( $request->get_param( 'note' ) ?? '' ) );
					return is_wp_error( $r ) ? $r : new WP_REST_Response( $r, 202 );
				},
				'permission_callback' => 'captaincore_permission_check',
			],
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/kinsta-backups/(?P<backup_id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => function ( WP_REST_Request $request ) use ( $kinsta_backup_site ) {
				$p = $kinsta_backup_site( $request );
				if ( is_wp_error( $p ) ) {
					return $p;
				}
				$r = CaptainCore\Providers\Kinsta::delete_backup( (int) $p['id'], (string) $p['environment'], (int) $p['backup_id'] );
				return is_wp_error( $r ) ? $r : new WP_REST_Response( $r, 202 );
			},
			'permission_callback' => 'captaincore_permission_check',
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/kinsta-backups/(?P<backup_id>[\d]+)/restore', [
			'methods'             => 'POST',
			'callback'            => function ( WP_REST_Request $request ) use ( $kinsta_backup_site ) {
				$p = $kinsta_backup_site( $request );
				if ( is_wp_error( $p ) ) {
					return $p;
				}
				$r = CaptainCore\Providers\Kinsta::restore_backup( (int) $p['id'], (string) $p['environment'], (int) $p['backup_id'], (string) ( $request->get_param( 'target' ) ?? '' ) );
				return is_wp_error( $r ) ? $r : new WP_REST_Response( $r, 202 );
			},
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	// A customer's teammates, for staff starting a conversation (New message).
	register_rest_route(
		'captaincore/v1', '/chat/customers/(?P<id>[\d]+)/teammates', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $request ) {
				return [ 'teammates' => CaptainCore\ChatNotify::teammates_of( (int) $request['id'] ) ];
			},
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	// People who share an account with the conversation's customer, who
	// could be added as teammates. For that customer, or staff.
	register_rest_route(
		'captaincore/v1', '/chat/conversations/(?P<id>[\d]+)/teammates', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $request ) {
				$uid = get_current_user_id();
				if ( ! CaptainCore\Chat::viewable( $uid, (int) $request['id'] ) ) {
					return new WP_Error( 'not_found', 'Conversation not found.', [ 'status' => 404 ] );
				}
				return [ 'teammates' => CaptainCore\ChatNotify::teammates( $uid, (int) $request['id'] ) ];
			},
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/conversations/(?P<id>[\d]+)/messages', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_chat_message_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/conversations/(?P<id>[\d]+)/read', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_chat_read_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	// Conversations waiting on a person, for Grok Bot's triage routine
	// (Chat::unattended). It answers with internal notes (agent=grok-bot).
	register_rest_route(
		'captaincore/v1', '/chat/unattended', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $r ) {
				return [ 'conversations' => CaptainCore\Chat::unattended(
					(int) ( $r->get_param( 'min_wait' ) ?: 600 ),
					(int) ( $r->get_param( 'max_wait' ) ?: 172800 ),
					(int) ( $r->get_param( 'limit' ) ?: 10 )
				) ];
			},
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	// Triage (Chat::triage_*): every open conversation with its group for
	// the operators' Triage view; the queue an agent works (never triaged,
	// or a comment since), and setting or clearing one conversation's group.
	register_rest_route(
		'captaincore/v1', '/chat/triage', [
			'methods'             => 'GET',
			'callback'            => function () { return CaptainCore\Chat::triage_board( get_current_user_id() ); },
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	// Operators' Customers tab: who is signed in to the dashboard.
	register_rest_route(
		'captaincore/v1', '/chat/customers', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $r ) {
				return CaptainCore\Chat::signed_in_customers( (int) ( $r->get_param( 'days' ) ?: 7 ) );
			},
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/triage/pending', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $r ) {
				return CaptainCore\Chat::triage_pending(
					(int) ( $r->get_param( 'limit' ) ?: 10 ),
					null !== $r->get_param( 'quiet' ) ? (int) $r->get_param( 'quiet' ) : 172800,
					(int) ( $r->get_param( 'messages' ) ?: 30 )
				);
			},
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/conversations/(?P<id>[\d]+)/triage', [
			[
				'methods'             => 'POST',
				'callback'            => function ( WP_REST_Request $r ) { return CaptainCore\Chat::set_triage( get_current_user_id(), (int) $r['id'], (array) ( $r->get_json_params() ?: $r->get_body_params() ) ); },
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => function ( WP_REST_Request $r ) { return CaptainCore\Chat::discard_triage( get_current_user_id(), (int) $r['id'] ); },
				'permission_callback' => 'captaincore_permission_check',
			],
		]
	);

	// What a chat customer can access (operator sidebar).
	register_rest_route(
		'captaincore/v1', '/chat/customers/(?P<id>[\d]+)/access', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $r ) { return CaptainCore\Chat::customer_access( (int) $r['id'] ); },
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	// Operators' phone notifications (ChatPush): this device's push
	// subscription (POST adds, DELETE removes), GET lists devices and the
	// VAPID public key, POST /test sends a test to the caller's devices.
	register_rest_route(
		'captaincore/v1', '/chat/push', [
			[
				'methods'             => 'GET',
				'callback'            => function () { return CaptainCore\ChatPush::status( get_current_user_id() ); },
				'permission_callback' => 'captaincore_admin_permission_check',
			],
			[
				'methods'             => 'POST',
				'callback'            => function ( WP_REST_Request $r ) { return CaptainCore\ChatPush::subscribe( get_current_user_id(), (array) $r->get_json_params() ); },
				'permission_callback' => 'captaincore_admin_permission_check',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => function ( WP_REST_Request $r ) { return CaptainCore\ChatPush::unsubscribe( get_current_user_id(), (string) $r->get_param( 'endpoint' ) ); },
				'permission_callback' => 'captaincore_admin_permission_check',
			],
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/push/test', [
			'methods'             => 'POST',
			'callback'            => function () { return CaptainCore\ChatPush::test( get_current_user_id() ); },
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	// Mailgun route forward() for replies to chat emails. No login: the
	// handler checks Mailgun's signature and the per-conversation address.
	register_rest_route(
		'captaincore/v1', '/chat/inbound', [
			'methods'             => 'POST',
			'callback'            => [ 'CaptainCore\ChatNotify', 'inbound' ],
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/messages/(?P<id>[\d]+)', [
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => 'captaincore_chat_edit_func',
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => function ( WP_REST_Request $r ) { return CaptainCore\Chat::delete_message( get_current_user_id(), (int) $r['id'] ); },
				'permission_callback' => 'captaincore_admin_permission_check',
			],
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/messages/(?P<id>[\d]+)/revisions', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_chat_revisions_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	// Remove one earlier version from a message's edit history (operators).
	register_rest_route(
		'captaincore/v1', '/chat/messages/(?P<id>[\d]+)/revisions/(?P<revision>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => function ( WP_REST_Request $r ) { return CaptainCore\Chat::delete_revision( get_current_user_id(), (int) $r['id'], (int) $r['revision'] ); },
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/messages/(?P<id>[\d]+)/reactions', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_chat_react_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/chat/attachments/(?P<id>[\d]+)', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_chat_attachment_func',
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => function ( WP_REST_Request $r ) { return CaptainCore\Chat::delete_attachment( get_current_user_id(), (int) $r['id'] ); },
				'permission_callback' => 'captaincore_admin_permission_check',
			],
		]
	);

	// Reply emails' pictures: GET is public and signed (Chat::send_thumb);
	// POST takes a video frame a browser drew (Chat::save_thumb).
	register_rest_route(
		'captaincore/v1', '/chat/attachments/(?P<id>[\d]+)/thumb', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_chat_thumb_func',
				'permission_callback' => '__return_true',
				'show_in_index'       => false,
			],
			[
				'methods'             => 'POST',
				'callback'            => 'captaincore_chat_thumb_save_func',
				'permission_callback' => 'captaincore_permission_check',
			],
		]
	);

	// AI Relay (app/AiRelay.php). Signup is public and answers the same way
	// for known and unknown emails; everything else needs a signed-in user.
	register_rest_route(
		'captaincore/v1', '/ai-relay', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_ai_relay_state_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/ai-relay/signup', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_ai_relay_signup_func',
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/ai-relay/signup/finish', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_ai_relay_signup_finish_func',
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/ai-relay/files', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_ai_relay_file_add_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/ai-relay/files/(?P<id>[a-f0-9]{16})', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_ai_relay_file_delete_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/ai-relay/projects', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_ai_relay_projects_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/ai-relay/projects/(?P<id>[\d]+)', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_ai_relay_project_func',
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'PUT',
				'callback'            => 'captaincore_ai_relay_project_update_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
		]
	);

	register_rest_route(
		'captaincore/v1', '/ai-relay/projects/(?P<id>[\d]+)/messages', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_ai_relay_message_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/ai-relay/projects/(?P<id>[\d]+)/site', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_ai_relay_create_site_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/ai-relay/projects/(?P<id>[\d]+)/launch', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_ai_relay_launch_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/ai-relay/projects/(?P<id>[\d]+)/files/(?P<file>[a-f0-9]{16})', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_ai_relay_file_download_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/ai-relay/requests', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_ai_relay_submit_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	// List for the v3 site-requests queue (v1 embedded this server-side at
	// boot). Same scoping as the writes: admins see every user's requests.
	register_rest_route(
		'captaincore/v1', '/site-requests', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_requests_list_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-requests/back', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_requests_back_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-requests/continue', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_requests_continue_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-requests/update', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_site_requests_update_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-requests/delete', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_requests_delete_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/configurations/global', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_configurations_save_global_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/defaults/global', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_defaults_save_global_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	// Phase 7: Site Detail & Admin
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/stats/share', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_sites_stats_share_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/stats', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_sites_stats_func',
			'permission_callback' => 'captaincore_stats_read_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/stats/top-pages', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_sites_stats_top_pages_func',
			'permission_callback' => 'captaincore_stats_read_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/stats/top-referrers', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_sites_stats_top_referrers_func',
			'permission_callback' => 'captaincore_stats_read_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/stats/token', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_sites_stats_token_get_func',
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'POST',
				'callback'            => 'captaincore_sites_stats_token_create_func',
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => 'captaincore_sites_stats_token_delete_func',
				'permission_callback' => 'captaincore_permission_check',
			],
		]
	);

	register_rest_route(
		'captaincore/v1', '/accounts/(?P<id>[\d]+)', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_accounts_update_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/domains/(?P<id>[\d]+)/account', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_domains_update_account_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/timeline', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_sites_timeline_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/accounts/(?P<id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_accounts_delete_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/snapshot-link/(?P<snapshot_id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_sites_snapshot_link_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/settings', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_sites_update_settings_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/fathom', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_sites_update_fathom_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/mailgun', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_sites_update_mailgun_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/accounts/(?P<id>[\d]+)/plan', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_accounts_update_plan_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	// Phase 8: Site Install/CLI Operations
	register_rest_route(
		'captaincore/v1', '/sites/cli', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_sites_cli_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/jobs/(?P<id>[a-zA-Z0-9-]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_jobs_get_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/my-jobs/(?P<token>[a-zA-Z0-9]+)', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $request ) {
				$token   = $request['token'];
				$user_id = get_current_user_id();

				$job_tokens = new CaptainCore\JobTokens();
				$results    = $job_tokens->where( [ 'token' => $token, 'user_id' => $user_id ] );

				if ( empty( $results ) ) {
					return new WP_Error( 'not_found', 'Job not found.', [ 'status' => 404 ] );
				}

				$job     = $results[0];
				$task_id = $job->task_id;

				if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
					add_filter( 'https_ssl_verify', '__return_false' );
				}

				$data = [
					'timeout' => 45,
					'headers' => [
						'Content-Type' => 'application/json; charset=utf-8',
						'token'        => captaincore_get_cli_token(),
					],
					'method' => 'GET',
				];

				$raw_response = wp_remote_get( captaincore_cli_address() . "/task/{$task_id}", $data );
				if ( is_wp_error( $raw_response ) ) {
					return new WP_Error( 'request_failed', $raw_response->get_error_message(), [ 'status' => 500 ] );
				}

				$http_code = wp_remote_retrieve_response_code( $raw_response );
				$body      = wp_remote_retrieve_body( $raw_response );

				if ( $http_code !== 200 ) {
					return new WP_Error( 'cli_error', "CLI server returned HTTP {$http_code}: {$body}", [ 'status' => 502 ] );
				}

				$response = json_decode( $body );
				if ( ! $response ) {
					return new WP_Error( 'parse_error', "Failed to parse CLI response: {$body}", [ 'status' => 502 ] );
				}

				// A finished job carries its output whether it succeeded or failed.
				if ( in_array( $response->Status ?? '', [ "Completed", "Failed" ], true ) ) {
					$result = [
						"response" => $response->Response,
						"status"   => strtolower( $response->Status ),
						"token"    => $token,
					];
					if ( ( $job->command ?? '' ) === 'backup_download' && is_string( $response->Response ) ) {
						$download_url = captaincore_extract_backup_download_url( $response->Response );
						if ( $download_url !== '' ) {
							$result['download_url'] = $download_url;
						}
					}
					return $result;
				}

				$status = isset( $response->Status ) ? strtolower( $response->Status ) : 'unknown';
				$result = [ "status" => $status, "token" => $token ];
				if ( isset( $response->progress ) ) {
					$result["progress"] = $response->progress;
				}
				return $result;
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/my-jobs/(?P<token>[a-zA-Z0-9]+)/stream', [
			'methods'             => 'GET',
			'callback'            => function ( WP_REST_Request $request ) {
				$token   = $request['token'];
				$user_id = get_current_user_id();

				$job_tokens = new CaptainCore\JobTokens();
				$results    = $job_tokens->where( [ 'token' => $token, 'user_id' => $user_id ] );

				if ( empty( $results ) ) {
					return new WP_Error( 'not_found', 'Job not found.', [ 'status' => 404 ] );
				}

				$task_id = $results[0]->task_id;

				header( 'Content-Type: text/event-stream' );
				header( 'Cache-Control: no-cache' );
				header( 'Connection: keep-alive' );
				header( 'X-Accel-Buffering: no' );

				while ( ob_get_level() ) {
					ob_end_clean();
				}

				$url = captaincore_cli_address() . "/task/{$task_id}/stream";
				$ch  = curl_init( $url );
				curl_setopt( $ch, CURLOPT_HTTPHEADER, [
					'Content-Type: application/json; charset=utf-8',
					'token: ' . captaincore_get_cli_token(),
				] );
				curl_setopt( $ch, CURLOPT_WRITEFUNCTION, function ( $ch, $data ) {
					echo $data;
					flush();
					return strlen( $data );
				} );

				if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
					curl_setopt( $ch, CURLOPT_SSL_VERIFYPEER, false );
				}

				curl_exec( $ch );
				curl_close( $ch );
				exit;
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/my-jobs/(?P<token>[a-zA-Z0-9]+)', [
			'methods'             => 'DELETE',
			'callback'            => function ( WP_REST_Request $request ) {
				$token   = $request['token'];
				$user_id = get_current_user_id();

				$job_tokens = new CaptainCore\JobTokens();
				$results    = $job_tokens->where( [ 'token' => $token, 'user_id' => $user_id ] );

				if ( empty( $results ) ) {
					return new WP_Error( 'not_found', 'Job not found.', [ 'status' => 404 ] );
				}

				$job     = $results[0];
				$task_id = $job->task_id;

				if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
					add_filter( 'https_ssl_verify', '__return_false' );
				}

				$data = [
					'timeout' => 45,
					'headers' => [
						'Content-Type' => 'application/json; charset=utf-8',
						'token'        => captaincore_get_cli_token(),
					],
					'method' => 'DELETE',
				];

				wp_remote_request( captaincore_cli_address() . "/task/{$task_id}", $data );

				return [ "status" => "cancelled" ];
			},
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	// Custom endpoint for CaptainCore configurations
	register_rest_route(
		'captaincore/v1', '/configurations/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_configurations_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/configurations/', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_configurations_update_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_billing_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/subscriptions/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_subscriptions_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/subscriptions/(?P<id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_subscription_details_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/upcoming_subscriptions/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_upcoming_subscriptions_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	// Custom endpoint for keys
	register_rest_route(
		'captaincore/v1', '/keys/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_keys_func',
			// Fleet management keys — the callback already returned [] for
			// non-admins; the route now refuses outright.
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/keys', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_keys_create_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/keys/(?P<id>[\d]+)', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_keys_update_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/keys/(?P<id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_keys_delete_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/keys/(?P<id>[\d]+)/primary', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_keys_set_primary_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	// Servers CaptainCore runs itself (hosting nodes) — admin only.
	register_rest_route(
		'captaincore/v1', '/servers', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_servers_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
			[
				'methods'             => 'POST',
				'callback'            => 'captaincore_servers_create_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-z][a-z0-9]{0,19})/backups/(?P<backup_id>[0-9a-f]{8,64})/restore-to-server', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_backup_restore_to_server_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/environments/deploy', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_environments_deploy_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/environments-on-server', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_environment_on_server_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/locations', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_servers_locations_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/sites', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_servers_place_site_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/(?P<id>[\d]+)/sites', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_servers_add_site_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/(?P<id>[\d]+)/containers/(?P<ct>[a-z0-9][a-z0-9-]{0,62})', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_servers_container_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/(?P<id>[\d]+)/containers/(?P<ct>[a-z0-9][a-z0-9-]{0,62})/restart', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_servers_container_restart_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/(?P<id>[\d]+)/containers/(?P<ct>[a-z0-9][a-z0-9-]{0,62})/purge', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_servers_container_purge_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/(?P<id>[\d]+)/containers/(?P<ct>[a-z0-9][a-z0-9-]{0,62})/wordpress', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_servers_container_wordpress_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/(?P<id>[\d]+)/guard', [
			'methods'             => [ 'GET', 'POST' ],
			'callback'            => 'captaincore_servers_guard_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/(?P<id>[\d]+)/apply-all', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_servers_apply_all_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/(?P<id>[\d]+)/logs', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_servers_logs_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/(?P<id>[\d]+)/stats', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_servers_stats_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/servers/(?P<id>[\d]+)', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_servers_get_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
			[
				'methods'             => 'PUT',
				'callback'            => 'captaincore_servers_update_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => 'captaincore_servers_delete_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
		]
	);

	// Hosting configuration for sites on our own servers — admin only.
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/hosting', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_site_hosting_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
			[
				'methods'             => 'PUT',
				'callback'            => 'captaincore_site_hosting_update_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/hosting/(?P<action>restore|apply|temporary-domain)', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_hosting_action_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/hosting/(?P<action>staging|deploy)', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_hosting_deploy_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/hosting/remove', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_hosting_remove_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	// Site settings any host offers: customers with access to the site too.
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/host-settings', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_site_settings_func',
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'POST',
				'callback'            => 'captaincore_site_settings_update_func',
				'permission_callback' => 'captaincore_permission_check',
			],
		]
	);

	// Kinsta's bot protection of one environment (KinstaBots).
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/bot-protection', [
			[
				'methods'             => 'GET',
				'callback'            => [ 'CaptainCore\KinstaBots', 'read' ],
				'permission_callback' => 'captaincore_permission_check',
			],
			[
				'methods'             => 'POST',
				'callback'            => [ 'CaptainCore\KinstaBots', 'change' ],
				'permission_callback' => 'captaincore_permission_check',
			],
			'show_in_index' => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/cache/clear', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_cache_clear_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/(?P<environment>[a-zA-Z0-9-]+)/restart-php', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_restart_php_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/hosting/cache', [
			'methods'             => [ 'GET', 'POST' ],
			'callback'            => 'captaincore_site_hosting_cache_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/hosting/apm', [
			'methods'             => [ 'GET', 'POST' ],
			'callback'            => 'captaincore_site_hosting_apm_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/hosting/mail', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_hosting_mail_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/hosting/backups', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_site_hosting_backups_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
			[
				'methods'             => 'POST',
				'callback'            => 'captaincore_site_hosting_backups_action_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
		]
	);

	// Operator SSH public keys for sites on our own servers — admin only.
	register_rest_route(
		'captaincore/v1', '/me/ssh-keys', [
			[ 'methods' => 'GET', 'callback' => 'captaincore_my_ssh_keys_func', 'permission_callback' => 'captaincore_permission_check' ],
			[ 'methods' => 'POST', 'callback' => 'captaincore_my_ssh_keys_create_func', 'permission_callback' => 'captaincore_permission_check' ],
		]
	);
	register_rest_route(
		'captaincore/v1', '/me/ssh-keys/(?P<id>[\d]+)', [
			'methods' => 'DELETE', 'callback' => 'captaincore_my_ssh_keys_delete_func', 'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/public-keys', [
			[
				'methods'             => 'GET',
				'callback'            => 'captaincore_public_keys_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
			[
				'methods'             => 'POST',
				'callback'            => 'captaincore_public_keys_create_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
		]
	);

	register_rest_route(
		'captaincore/v1', '/public-keys/(?P<id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_public_keys_delete_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/public-keys/deploy', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_public_keys_deploy_func',
			'permission_callback' => 'captaincore_admin_permission_check',
		]
	);

	// Custom endpoint for defaults
	register_rest_route(
		'captaincore/v1', '/defaults/', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_defaults_func',
			// Fleet-wide defaults (incl. default admin users) — admin only.
			// Per-account defaults live at /accounts/{id}/defaults.
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);

	// Report endpoints (admin only)
	register_rest_route(
		'captaincore/v1', '/report/send', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_report_send_func',
			'permission_callback' => function() {
				return is_user_logged_in();
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/report/preview', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_report_preview_func',
			'permission_callback' => function() {
				return is_user_logged_in();
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/report/default-recipient', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_report_default_recipient_func',
			'permission_callback' => function() {
				return is_user_logged_in();
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/scheduled-reports', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_scheduled_reports_list_func',
			'permission_callback' => function() {
				return is_user_logged_in();
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/scheduled-reports', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_scheduled_reports_create_func',
			'permission_callback' => function() {
				return is_user_logged_in();
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/scheduled-reports/(?P<id>\d+)', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_scheduled_reports_update_func',
			'permission_callback' => function() {
				return is_user_logged_in();
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/scheduled-reports/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_scheduled_reports_delete_func',
			'permission_callback' => function() {
				return is_user_logged_in();
			},
			'show_in_index'       => false,
		]
	);

	// Account Report endpoints (admin only)
	register_rest_route(
		'captaincore/v1', '/account-report/send', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_account_report_send_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/account-report/preview', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_account_report_preview_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/account-report/default-recipient', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_account_report_default_recipient_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Web Risk Logs endpoint (admin only)
	register_rest_route(
		'captaincore/v1', '/web-risk-logs', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_web_risk_logs_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Security Threats endpoint (admin only) — queries Security Finder vulnerability database
	register_rest_route(
		'captaincore/v1', '/security-threats', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_security_threats_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/security-threats/affected-sites', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_security_threats_affected_sites_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'args'                => [
				'slug'    => [ 'required' => true, 'type' => 'string' ],
				'version' => [ 'required' => true, 'type' => 'string' ],
				'type'    => [ 'required' => true, 'type' => 'string' ],
			],
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/security-threats/track', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_security_threats_track_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'args'                => [
				'slug'    => [ 'required' => true, 'type' => 'string' ],
				'version' => [ 'required' => true, 'type' => 'string' ],
				'type'    => [ 'required' => true, 'type' => 'string' ],
				'status'  => [ 'required' => true, 'type' => 'string' ],
			],
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/security-threats/note', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_security_threats_note_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'args'                => [
				'slug'    => [ 'required' => true, 'type' => 'string' ],
				'version' => [ 'required' => true, 'type' => 'string' ],
				'type'    => [ 'required' => true, 'type' => 'string' ],
				'note'    => [ 'required' => true, 'type' => 'string' ],
			],
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/security-threats/resolve', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_security_threats_resolve_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'args'                => [
				'slug'    => [ 'required' => true, 'type' => 'string' ],
				'version' => [ 'required' => true, 'type' => 'string' ],
				'type'    => [ 'required' => true, 'type' => 'string' ],
				'note'    => [ 'required' => false, 'type' => 'string' ],
			],
			'show_in_index'       => false,
		]
	);

	// Security coverage endpoint (admin only) — hash-based fleet audit coverage metrics
	register_rest_route(
		'captaincore/v1', '/security-coverage', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_security_coverage_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Security coverage map (admin only) — one cell per plugin/theme slug across
	// the fleet, ranked by install count, colored by the worst audited build.
	register_rest_route(
		'captaincore/v1', '/security-coverage/map', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_security_coverage_map_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'args'                => [
				'type'    => [ 'required' => false, 'type' => 'string' ],
				'refresh' => [ 'required' => false, 'type' => 'string' ],
			],
			'show_in_index'       => false,
		]
	);

	// Security coverage map detail (admin only) — findings for one content hash,
	// ADMIN projection (embargoed findings included; operators only).
	register_rest_route(
		'captaincore/v1', '/security-coverage/hash/(?P<hash>[a-fA-F0-9]{64})', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_security_coverage_hash_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Component queue endpoint (admin only) — un-audited component hashes across the fleet
	register_rest_route(
		'captaincore/v1', '/component-queue', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_component_queue_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Update queue endpoint (admin only) — unaudited / out-of-date components with
	// the version they should move to (wp.org-latest when known, else fleet-latest).
	// Read-only; the cache is built by `wp captaincore update-queue` on a schedule.
	register_rest_route(
		'captaincore/v1', '/update-queue', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_update_queue_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Update queue action — dispatch a fleet update for one component.
	// drift --steer is the only slug-scoped fleet updater (converges drifted
	// sites to the latest build already present in the fleet).
	register_rest_route(
		'captaincore/v1', '/update-queue/run', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_update_queue_run_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Component hashes endpoint — all distinct hashes for a slug+version across the fleet
	register_rest_route(
		'captaincore/v1', '/component-hashes', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_component_hashes_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Component sites endpoint (admin only) — live environments matching a component
	register_rest_route(
		'captaincore/v1', '/component-sites', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_component_sites_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Fleet site counts endpoint (admin only) — slug|type → site_count map
	register_rest_route(
		'captaincore/v1', '/fleet-site-counts', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_fleet_site_counts_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Fleet severity counts endpoint (admin only) — fleet-active component severity summary
	register_rest_route(
		'captaincore/v1', '/fleet-severity-counts', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_fleet_severity_counts_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Malware alert endpoint (admin only) — sends malware alert email via Mailer
	register_rest_route(
		'captaincore/v1', '/malware-alert', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_malware_alert_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'args'                => [
				'site_name'   => [ 'required' => true, 'type' => 'string' ],
				'environment' => [ 'required' => false, 'type' => 'string' ],
				'home_url'    => [ 'required' => false, 'type' => 'string' ],
				'domain'      => [ 'required' => false, 'type' => 'string' ],
				'findings'    => [ 'required' => true, 'type' => 'array' ],
			],
			'show_in_index'       => false,
		]
	);

	// Security Patches endpoints
	register_rest_route(
		'captaincore/v1', '/security-patches', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_security_patches_register_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/security-patches', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_security_patches_list_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/security-patches/(?P<id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_security_patches_delete_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/security-patches/check', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_security_patches_check_func',
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/security-patches/manifest', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_security_patches_manifest_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Checksum Failures endpoint (admin only)
	register_rest_route(
		'captaincore/v1', '/checksum-failures', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_checksum_failures_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Plugin Checksum Failures endpoint (admin only) — fleet-wide plugin
	// file mismatches against wordpress.org published checksums. Ordered by
	// number of mismatched files descending to surface worst offenders first.
	register_rest_route(
		'captaincore/v1', '/plugin-checksum-failures', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_plugin_checksum_failures_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Plugin diff preview — runs `captaincore ssh <site> --script=plugin-diff
	// --plugin=<slug>` on demand and returns the unified diff between the
	// installed plugin and a clean copy from wordpress.org.
	register_rest_route(
		'captaincore/v1', '/plugin-diff-preview', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_plugin_diff_preview_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// File manager — browse/read files within an environment's home directory.
	// Runs `captaincore ssh <target> --script=file-manager` synchronously via
	// the CLI dispatch server; the remote script enforces the home-dir lock.
	// HTTP DELETE removes one regular file (never a directory or symlink).
	register_rest_route(
		'captaincore/v1', '/environment/(?P<id>[\d]+)/files', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_environment_files_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
			'args'                => [
				'path'   => [ 'default' => '' ],
				'action' => [
					'default'           => 'list',
					'validate_callback' => function( $value ) { return in_array( $value, [ 'list', 'view' ], true ); },
				],
			],
		]
	);
	register_rest_route(
		'captaincore/v1', '/environment/(?P<id>[\d]+)/files', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_environment_files_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
			'args'                => [
				'path' => [ 'required' => true ],
			],
		]
	);

	// Email subscription management (public endpoint)
	register_rest_route(
		'captaincore/v1', '/email/subscription', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_email_subscription_func',
			'permission_callback' => '__return_true',
			'show_in_index'       => false,
		]
	);

	// ACH Bank Account Payment Methods
	register_rest_route(
		'captaincore/v1', '/billing/ach/setup-intent', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_ach_create_setup_intent',
			'permission_callback' => function() {
				return is_user_logged_in();
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/ach/payment-method', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_ach_add_payment_method',
			'permission_callback' => function() {
				return is_user_logged_in();
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/ach/verify', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_ach_verify_bank_account',
			'permission_callback' => function() {
				return is_user_logged_in();
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/ach/pending', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_ach_get_pending_verifications',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	register_rest_route(
		'captaincore/v1', '/billing/ach/admin-verify', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_ach_admin_verify_bank_account',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
			'show_in_index'       => false,
		]
	);

	// Phase 9: Stragglers
	register_rest_route(
		'captaincore/v1', '/requested-sites', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_requested_sites_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/update', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_sites_update_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/kinsta-accounts', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_kinsta_accounts_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/kinsta-link', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_kinsta_link_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/kinsta/links', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_kinsta_links_audit_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/kinsta/links/fix-accounts', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_kinsta_links_fix_accounts_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/identity', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_site_identity_update_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/environments', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_environment_create_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/environments/connect', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_environment_connect_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/environments/(?P<environment_id>[\d]+)', [
			[
				'methods'             => 'PUT',
				'callback'            => 'captaincore_site_environment_update_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => 'captaincore_site_environment_delete_func',
				'permission_callback' => 'captaincore_admin_permission_check',
			],
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/accounts', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_site_accounts_update_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/details', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_sites_details_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/fetch', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_sites_fetch_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/listen-processes', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_listen_processes_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/users', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_sites_users_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/dns/(?P<id>[\d]+)/bulk', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_dns_bulk_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/wp-plugins', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_fetch_plugins_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/wp-themes', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_fetch_themes_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/mailgun-events', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_mailgun_events_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/configs', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_fetch_configs_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/site-accounts', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_create_site_account_func',
			'permission_callback' => 'captaincore_admin_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/usage-breakdown', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_usage_breakdown_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/update-logs', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_sites_update_logs_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);
	register_rest_route(
		'captaincore/v1', '/providers/kinsta/check-verification', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_check_verification_func',
			'permission_callback' => 'captaincore_permission_check',
			'show_in_index'       => false,
		]
	);

	// Security Audits — malware investigation reports linked to sites
	register_rest_route(
		'captaincore/v1', '/site-audits', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_audits_list_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_audits_create_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits/(?P<id>[\d]+)', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_audits_get_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits/(?P<id>[\d]+)', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_site_audits_update_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits/(?P<id>[\d]+)/html', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_site_audits_html_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits/(?P<id>[\d]+)/findings', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_audits_add_finding_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits/(?P<id>[\d]+)/findings/(?P<finding_id>[\d]+)', [
			'methods'             => 'PUT',
			'callback'            => 'captaincore_site_audits_update_finding_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits/(?P<id>[\d]+)/findings/(?P<finding_id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_site_audits_delete_finding_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
		]
	);

	register_rest_route(
		'captaincore/v1', '/sites/(?P<id>[\d]+)/site-audits', [
			'methods'             => 'GET',
			'callback'            => 'captaincore_sites_site_audits_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits/(?P<id>[\d]+)/publish', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_audits_publish_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits/(?P<id>[\d]+)/publish', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_site_audits_unpublish_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits/request', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_audits_request_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits/(?P<id>[\d]+)/cancel', [
			'methods'             => 'POST',
			'callback'            => 'captaincore_site_audits_cancel_func',
			'permission_callback' => 'captaincore_permission_check',
		]
	);

	register_rest_route(
		'captaincore/v1', '/site-audits/(?P<id>[\d]+)', [
			'methods'             => 'DELETE',
			'callback'            => 'captaincore_site_audits_delete_func',
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
		]
	);

};

/**
 * REST endpoint: Create SetupIntent for ACH bank account collection
 */
function captaincore_ach_create_setup_intent( WP_REST_Request $request ) {
	$user = new CaptainCore\User();
	$result = $user->create_ach_setup_intent();
	
	if ( isset( $result->error ) ) {
		return new WP_Error( 'setup_intent_error', $result->error, [ 'status' => 400 ] );
	}
	
	return rest_ensure_response( $result );
}

/**
 * REST endpoint: Add ACH payment method after SetupIntent completion
 */
function captaincore_ach_add_payment_method( WP_REST_Request $request ) {
	
	$params = $request->get_json_params();
	$setup_intent_id = sanitize_text_field( $params['setup_intent_id'] ?? '' );
	
	if ( empty( $setup_intent_id ) ) {
		return new WP_Error( 'missing_param', 'setup_intent_id is required', [ 'status' => 400 ] );
	}
	
	$user = new CaptainCore\User();
	$result = $user->add_ach_payment_method( $setup_intent_id );
	
	if ( isset( $result->error ) ) {
		return new WP_Error( 'add_payment_error', $result->error, [ 'status' => 400 ] );
	}
	
	return rest_ensure_response( $result );
}

/**
 * REST endpoint: Verify bank account using its micro-deposit (SM code or two amounts)
 */
function captaincore_ach_verify_bank_account( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	$token_id = $params['token_id'] ?? '';
	$amounts = $params['amounts'] ?? [];
	$descriptor_code = sanitize_text_field( $params['descriptor_code'] ?? '' );
	
	// Handle both ACH tokens (string like "ach_xxx") and legacy WC tokens (integer)
	if ( is_numeric( $token_id ) ) {
		$token_id = intval( $token_id );
	} else {
		$token_id = sanitize_text_field( $token_id );
	}
	
	if ( empty( $token_id ) ) {
		return new WP_Error( 'missing_param', 'token_id is required', [ 'status' => 400 ] );
	}
	
	if ( $descriptor_code === '' && ( ! is_array( $amounts ) || count( $amounts ) !== 2 ) ) {
		return new WP_Error( 'invalid_amounts', 'The deposit code or two deposit amounts are required', [ 'status' => 400 ] );
	}
	
	$amounts = is_array( $amounts ) ? array_map( 'intval', $amounts ) : [];
	
	$user = new CaptainCore\User();
	$result = $user->verify_bank_account( $token_id, $amounts, $descriptor_code );
	
	if ( isset( $result->error ) ) {
		return new WP_Error( 'verify_error', $result->error, [ 'status' => 400 ] );
	}
	
	return rest_ensure_response( $result );
}

/**
 * REST endpoint: Get all pending ACH verifications (admin only)
 */
function captaincore_ach_get_pending_verifications( WP_REST_Request $request ) {
	$pending = CaptainCore\User::get_pending_ach_verifications();
	return rest_ensure_response( $pending );
}

/**
 * REST endpoint: Admin verify bank account on behalf of customer
 */
function captaincore_ach_admin_verify_bank_account( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	$token_id = $params['token_id'] ?? '';
	$user_id = intval( $params['user_id'] ?? 0 );
	$amounts = $params['amounts'] ?? [];
	$descriptor_code = sanitize_text_field( $params['descriptor_code'] ?? '' );
	
	// Handle both ACH tokens (string like "ach_xxx") and legacy WC tokens (integer)
	if ( is_numeric( $token_id ) ) {
		$token_id = intval( $token_id );
	} else {
		$token_id = sanitize_text_field( $token_id );
	}
	
	if ( empty( $token_id ) ) {
		return new WP_Error( 'missing_param', 'token_id is required', [ 'status' => 400 ] );
	}
	
	if ( $descriptor_code === '' && ( ! is_array( $amounts ) || count( $amounts ) !== 2 ) ) {
		return new WP_Error( 'invalid_amounts', 'The deposit code or two deposit amounts are required', [ 'status' => 400 ] );
	}
	
	$amounts = is_array( $amounts ) ? array_map( 'intval', $amounts ) : [];
	
	// For ACH tokens stored in user meta, we need the user_id
	if ( is_string( $token_id ) && strpos( $token_id, 'ach_' ) === 0 ) {
		if ( empty( $user_id ) ) {
			return new WP_Error( 'missing_param', 'user_id is required for ACH tokens', [ 'status' => 400 ] );
		}
		$token_owner = new CaptainCore\User( $user_id, true );
	} else {
		// Get the WC token to find the owner
		$token = WC_Payment_Tokens::get( $token_id );
		if ( ! $token ) {
			return new WP_Error( 'token_not_found', 'Payment token not found', [ 'status' => 404 ] );
		}
		$token_owner = new CaptainCore\User( $token->get_user_id(), true );
	}
	
	$result = $token_owner->verify_bank_account( $token_id, $amounts, $descriptor_code );
	
	if ( isset( $result->error ) ) {
		return new WP_Error( 'verify_error', $result->error, [ 'status' => 400 ] );
	}
	
	return rest_ensure_response( $result );
}

/**
 * REST endpoint: Send maintenance report email
 */
function captaincore_report_send_func( WP_REST_Request $request ) {
	$params     = $request->get_json_params();
	$site_ids   = $params['site_ids'] ?? [];
	$start_date = $params['start_date'] ?? '';
	$end_date   = $params['end_date'] ?? '';
	$recipient  = $params['recipient'] ?? '';

	if ( empty( $site_ids ) ) {
		return new WP_Error( 'missing_sites', 'At least one site is required.', [ 'status' => 400 ] );
	}

	if ( empty( $recipient ) ) {
		return new WP_Error( 'missing_recipient', 'Recipient email is required.', [ 'status' => 400 ] );
	}

	// wp_mail() splits on commas, so an unvalidated value fans one request out
	// to a list of addresses from the fleet's authenticated sender.
	$recipient = sanitize_email( $recipient );
	if ( ! is_email( $recipient ) ) {
		return new WP_Error( 'invalid_recipient', 'A valid recipient email is required.', [ 'status' => 400 ] );
	}

	// Sites::verify() rather than a hand-rolled loop: foreach over a non-array
	// runs zero times, so a scalar site_ids slipped past the guard entirely
	// while the consumer still indexed it. verify() rejects non-arrays, empty
	// arrays and non-numeric ids, and fails closed.
	if ( ! current_user_can( 'manage_options' ) && ! ( new CaptainCore\Sites )->verify( $site_ids ) ) {
		return new WP_Error( 'unauthorized_site', 'You do not have access to one or more of the selected sites.', [ 'status' => 403 ] );
	}

	$result = CaptainCore\Report::send( $site_ids, $start_date, $end_date, $recipient );

	if ( $result ) {
		return [ 'success' => true, 'message' => "Report sent to {$recipient}" ];
	}

	return new WP_Error( 'send_failed', 'Failed to send report.', [ 'status' => 500 ] );
}

/**
 * REST endpoint: Preview maintenance report HTML
 */
function captaincore_report_preview_func( WP_REST_Request $request ) {
	$params     = $request->get_json_params();
	$site_ids   = $params['site_ids'] ?? [];
	$start_date = $params['start_date'] ?? '';
	$end_date   = $params['end_date'] ?? '';

	if ( empty( $site_ids ) ) {
		return new WP_Error( 'missing_sites', 'At least one site is required.', [ 'status' => 400 ] );
	}

	// Sites::verify() rather than a hand-rolled loop: foreach over a non-array
	// runs zero times, so a scalar site_ids slipped past the guard entirely
	// while the consumer still indexed it. verify() rejects non-arrays, empty
	// arrays and non-numeric ids, and fails closed.
	if ( ! current_user_can( 'manage_options' ) && ! ( new CaptainCore\Sites )->verify( $site_ids ) ) {
		return new WP_Error( 'unauthorized_site', 'You do not have access to one or more of the selected sites.', [ 'status' => 403 ] );
	}

	$html = CaptainCore\Report::preview( $site_ids, $start_date, $end_date );

	return [ 'html' => $html ];
}

/**
 * REST endpoint: Get default recipient email from billing account
 */
function captaincore_report_default_recipient_func( WP_REST_Request $request ) {
	$params   = $request->get_json_params();
	$site_ids = $params['site_ids'] ?? [];

	if ( empty( $site_ids ) ) {
		return new WP_Error( 'missing_sites', 'At least one site is required.', [ 'status' => 400 ] );
	}

	// Sites::verify() rather than a hand-rolled loop: foreach over a non-array
	// runs zero times, so a scalar site_ids slipped past the guard entirely
	// while the consumer still indexed it. verify() rejects non-arrays, empty
	// arrays and non-numeric ids, and fails closed.
	if ( ! current_user_can( 'manage_options' ) && ! ( new CaptainCore\Sites )->verify( $site_ids ) ) {
		return new WP_Error( 'unauthorized_site', 'You do not have access to one or more of the selected sites.', [ 'status' => 403 ] );
	}

	$email = CaptainCore\Report::get_default_recipient( $site_ids );

	return [ 'email' => $email ];
}

/**
 * REST endpoint: Send account-wide maintenance report
 */
function captaincore_account_report_send_func( WP_REST_Request $request ) {
	$params     = $request->get_json_params();
	$account_id = $params['account_id'] ?? '';
	$start_date = $params['start_date'] ?? '';
	$end_date   = $params['end_date'] ?? '';
	$recipient  = $params['recipient'] ?? '';

	if ( empty( $account_id ) ) {
		return new WP_Error( 'missing_account', 'Account ID is required.', [ 'status' => 400 ] );
	}

	if ( empty( $recipient ) ) {
		return new WP_Error( 'missing_recipient', 'Recipient email is required.', [ 'status' => 400 ] );
	}

	// wp_mail() splits on commas, so an unvalidated value fans one request out
	// to a list of addresses from the fleet's authenticated sender.
	$recipient = sanitize_email( $recipient );
	if ( ! is_email( $recipient ) ) {
		return new WP_Error( 'invalid_recipient', 'A valid recipient email is required.', [ 'status' => 400 ] );
	}

	$result = CaptainCore\Report::send_account( $account_id, $start_date, $end_date, $recipient );

	if ( $result ) {
		return [ 'success' => true, 'message' => "Account report sent to {$recipient}" ];
	}

	return new WP_Error( 'send_failed', 'Failed to send account report.', [ 'status' => 500 ] );
}

/**
 * REST endpoint: Preview account-wide maintenance report HTML
 */
function captaincore_account_report_preview_func( WP_REST_Request $request ) {
	$params     = $request->get_json_params();
	$account_id = $params['account_id'] ?? '';
	$start_date = $params['start_date'] ?? '';
	$end_date   = $params['end_date'] ?? '';

	if ( empty( $account_id ) ) {
		return new WP_Error( 'missing_account', 'Account ID is required.', [ 'status' => 400 ] );
	}

	$html = CaptainCore\Report::preview_account( $account_id, $start_date, $end_date );

	return [ 'html' => $html ];
}

/**
 * REST endpoint: Get default recipient email for an account
 */
function captaincore_account_report_default_recipient_func( WP_REST_Request $request ) {
	$params     = $request->get_json_params();
	$account_id = $params['account_id'] ?? '';

	if ( empty( $account_id ) ) {
		return new WP_Error( 'missing_account', 'Account ID is required.', [ 'status' => 400 ] );
	}

	$email = CaptainCore\Report::get_default_recipient_for_account( $account_id );

	return [ 'email' => $email ];
}

/**
 * REST endpoint: List all scheduled reports
 */
function captaincore_scheduled_reports_list_func( WP_REST_Request $request ) {
	$reports     = CaptainCore\ScheduledReports::all();
	$user_id     = get_current_user_id();
	$is_admin    = current_user_can( 'manage_options' );
	$result      = [];

	// Decode site_ids for each report and add site names
	foreach ( $reports as $report ) {
		// Non-admins can only see their own reports
		if ( ! $is_admin && (int) $report->user_id !== $user_id ) {
			continue;
		}

		$report->site_ids = json_decode( $report->site_ids, true );
		$report->site_names = [];
		$report->account_name = '';

		if ( ! empty( $report->account_id ) ) {
			$account = ( new CaptainCore\Account( $report->account_id, true ) )->get();
			$report->account_name = $account->name ?? '';
		} else {
			foreach ( $report->site_ids as $site_id ) {
				$site = new CaptainCore\Site( $site_id );
				if ( $site->get() ) {
					$report->site_names[] = $site->get()->name;
				}
			}
		}
		$result[] = $report;
	}

	return $result;
}

/**
 * REST endpoint: Create scheduled report
 */
/**
 * Whether the current user may have an account-wide report mailed to them.
 *
 * Membership alone is not enough. An account report embeds the account's whole
 * site list and its process-log timeline, and those are exactly what the
 * "sites" and "timeline" tiers govern everywhere else - Account::fetch() and
 * Sites::__construct() both consult them. Report::generate_account() does not,
 * so the tier has to be enforced here or a domains-only member can mail
 * themselves everything their tier exists to withhold.
 *
 * @param int $account_id Account the report covers.
 * @return bool
 */
function captaincore_can_receive_account_report( $account_id ) {
	$account_id = (int) $account_id;
	if ( current_user_can( 'manage_options' ) ) {
		return true;
	}
	$user = new CaptainCore\User;
	if ( $user->is_admin() ) {
		return true;
	}
	if ( ! captaincore_verify_permissions_account( $account_id ) ) {
		return false;
	}
	$perms = CaptainCore\User::tier_permissions( $user->account_level( $account_id ) );
	return ! empty( $perms['sites'] ) && ! empty( $perms['timeline'] );
}

function captaincore_scheduled_reports_create_func( WP_REST_Request $request ) {
	$params = $request->get_json_params();

	$site_ids   = $params['site_ids'] ?? [];
	$account_id = $params['account_id'] ?? '';
	$interval   = $params['interval'] ?? 'monthly';
	$recipient  = $params['recipient'] ?? '';

	if ( empty( $site_ids ) && empty( $account_id ) ) {
		return new WP_Error( 'missing_sites', 'At least one site or an account is required.', [ 'status' => 400 ] );
	}

	if ( empty( $recipient ) ) {
		return new WP_Error( 'missing_recipient', 'Recipient email is required.', [ 'status' => 400 ] );
	}

	// wp_mail() splits on commas, so an unvalidated value fans one request out
	// to a list of addresses from the fleet's authenticated sender.
	$recipient = sanitize_email( $recipient );
	if ( ! is_email( $recipient ) ) {
		return new WP_Error( 'invalid_recipient', 'A valid recipient email is required.', [ 'status' => 400 ] );
	}

	// Verify access to the requested account (unless admin). Without this a
	// non-admin could schedule an account-wide report for any account_id and
	// have its fleet data mailed to a recipient they control. The tier matters
	// as much as the membership: the report carries the site list and the
	// timeline, which lower tiers are not entitled to see.
	if ( ! empty( $account_id ) && ! captaincore_can_receive_account_report( $account_id ) ) {
		return new WP_Error( 'unauthorized_account', 'You do not have access to the selected account.', [ 'status' => 403 ] );
	}

	// Verify user has access to all requested sites (unless admin)
	if ( ! empty( $site_ids ) && ! current_user_can( 'manage_options' ) && ! ( new CaptainCore\Sites )->verify( $site_ids ) ) {
		return new WP_Error( 'unauthorized_site', 'You do not have access to one or more of the selected sites.', [ 'status' => 403 ] );
	}

	$create_data = [
		'site_ids'  => $site_ids,
		'interval'  => $interval,
		'recipient' => $recipient,
	];

	if ( ! empty( $account_id ) ) {
		$create_data['account_id'] = $account_id;
	}

	$id = CaptainCore\ScheduledReports::create( $create_data );

	return [ 'success' => true, 'id' => $id ];
}

/**
 * REST endpoint: Update scheduled report
 */
function captaincore_scheduled_reports_update_func( WP_REST_Request $request ) {
	$id       = $request->get_param( 'id' );
	$params   = $request->get_json_params();
	$user_id  = get_current_user_id();
	$is_admin = current_user_can( 'manage_options' );

	// Get the existing report
	$report = CaptainCore\ScheduledReports::get( $id );
	if ( ! $report ) {
		return new WP_Error( 'not_found', 'Scheduled report not found.', [ 'status' => 404 ] );
	}

	// Non-admins can only update their own reports
	if ( ! $is_admin && (int) $report->user_id !== $user_id ) {
		return new WP_Error( 'unauthorized', 'You do not have permission to update this report.', [ 'status' => 403 ] );
	}

	$update_data = [];
	if ( isset( $params['site_ids'] ) ) {
		// Verify user has access to all requested sites (unless admin)
		if ( ! $is_admin && ! ( new CaptainCore\Sites )->verify( $params['site_ids'] ) ) {
			return new WP_Error( 'unauthorized_site', 'You do not have access to one or more of the selected sites.', [ 'status' => 403 ] );
		}
		$update_data['site_ids'] = $params['site_ids'];
	}
	if ( isset( $params['interval'] ) ) {
		$update_data['interval'] = $params['interval'];
	}
	if ( isset( $params['recipient'] ) ) {
		// wp_mail() splits on commas, so an unvalidated value fans one report
		// out to a list of addresses from the fleet's authenticated sender.
		// The create path already validates this.
		$recipient = sanitize_email( $params['recipient'] );
		if ( ! is_email( $recipient ) ) {
			return new WP_Error( 'invalid_recipient', 'A valid recipient email is required.', [ 'status' => 400 ] );
		}
		$update_data['recipient'] = $recipient;
	}
	if ( array_key_exists( 'account_id', $params ) ) {
		// Verify access to the account being assigned (unless admin).
		if ( ! $is_admin && ! empty( $params['account_id'] ) && ! captaincore_can_receive_account_report( $params['account_id'] ) ) {
			return new WP_Error( 'unauthorized_account', 'You do not have access to the selected account.', [ 'status' => 403 ] );
		}
		$update_data['account_id'] = $params['account_id'];
	}

	CaptainCore\ScheduledReports::update_report( $id, $update_data );

	return [ 'success' => true ];
}

/**
 * REST endpoint: Delete scheduled report
 */
function captaincore_scheduled_reports_delete_func( WP_REST_Request $request ) {
	$id       = $request->get_param( 'id' );
	$user_id  = get_current_user_id();
	$is_admin = current_user_can( 'manage_options' );

	// Get the existing report
	$report = CaptainCore\ScheduledReports::get( $id );
	if ( ! $report ) {
		return new WP_Error( 'not_found', 'Scheduled report not found.', [ 'status' => 404 ] );
	}

	// Non-admins can only delete their own reports
	if ( ! $is_admin && (int) $report->user_id !== $user_id ) {
		return new WP_Error( 'unauthorized', 'You do not have permission to delete this report.', [ 'status' => 403 ] );
	}

	CaptainCore\ScheduledReports::delete_report( $id );

	return [ 'success' => true ];
}

/**
 * REST endpoint: List Web Risk check logs
 */
function captaincore_web_risk_logs_func( WP_REST_Request $request ) {
	return ( new CaptainCore\WebRiskLogs() )->list();
}

/**
 * REST endpoint: List environments with failed core checksums
 */
function captaincore_checksum_failures_func( WP_REST_Request $request ) {
	global $wpdb;

	$sites_table        = $wpdb->prefix . 'captaincore_sites';
	$environments_table = $wpdb->prefix . 'captaincore_environments';

	$results = $wpdb->get_results(
		"SELECT e.environment_id, e.environment, e.details, e.address, e.username, e.port, s.name as site_name, s.site_id
		 FROM {$environments_table} e
		 JOIN {$sites_table} s ON e.site_id = s.site_id
		 WHERE s.status = 'active'
		   AND e.details IS NOT NULL
		   AND e.details != ''"
	);

	$failures = [];
	foreach ( $results as $row ) {
		$details = json_decode( $row->details, true );
		if ( empty( $details['core_checksum_details']['status'] ) || $details['core_checksum_details']['status'] !== 'fail' ) {
			continue;
		}
		$checksum = $details['core_checksum_details'];
		$failures[] = [
			'site_name'              => $row->site_name,
			'site_id'                => (int) $row->site_id,
			'environment'            => $row->environment,
			'environment_id'         => (int) $row->environment_id,
			'home_url'               => $details['home_url'] ?? '',
			'address'                => $row->address ?? '',
			'username'               => $row->username ?? '',
			'port'                   => $row->port ?? '',
			'core_checksum_details'  => $checksum,
		];
	}

	return $failures;
}

/**
 * REST endpoint: List environments with plugin checksum mismatches.
 *
 * Returns an array of sites/environments where `wp plugin verify-checksums`
 * reported file mismatches against the wordpress.org published checksums,
 * ordered by error count descending. Used to drive the Security > Plugin
 * Checksums tab and to feed the "fork abandoned plugins" remediation workflow:
 * the `plugin_totals` key summarizes the fleet-wide count of mismatches per
 * plugin slug so operators can prioritize which plugins to fork/patch first.
 */
function captaincore_plugin_checksum_failures_func( WP_REST_Request $request ) {
	global $wpdb;

	$sites_table        = $wpdb->prefix . 'captaincore_sites';
	$environments_table = $wpdb->prefix . 'captaincore_environments';

	$results = $wpdb->get_results(
		"SELECT e.environment_id, e.environment, e.details, e.address, e.username, e.port, s.name as site_name, s.site as site_slug, s.site_id
		 FROM {$environments_table} e
		 JOIN {$sites_table} s ON e.site_id = s.site_id
		 WHERE s.status = 'active'
		   AND e.details IS NOT NULL
		   AND e.details != ''"
	);

	$failures      = [];
	$plugin_totals = [];

	foreach ( $results as $row ) {
		$details = json_decode( $row->details, true );
		if ( empty( $details['plugin_checksum_details']['status'] ) || $details['plugin_checksum_details']['status'] !== 'fail' ) {
			continue;
		}
		$plugin_checksum = $details['plugin_checksum_details'];
		$modified        = $plugin_checksum['modified'] ?? [];
		if ( empty( $modified ) ) {
			continue;
		}

		// Collect per-slug counts on this environment for the row summary.
		$slugs_on_env = [];
		foreach ( $modified as $entry ) {
			$slug = $entry['slug'] ?? '';
			if ( $slug === '' ) {
				continue;
			}
			$slugs_on_env[ $slug ] = ( $slugs_on_env[ $slug ] ?? 0 ) + 1;

			// Fleet-wide rollup: count sites affected AND total mismatched files.
			if ( ! isset( $plugin_totals[ $slug ] ) ) {
				$plugin_totals[ $slug ] = [
					'slug'          => $slug,
					'sites_count'   => 0,
					'files_count'   => 0,
					'site_ids'      => [],
				];
			}
			$plugin_totals[ $slug ]['files_count']++;
			if ( ! in_array( (int) $row->site_id, $plugin_totals[ $slug ]['site_ids'], true ) ) {
				$plugin_totals[ $slug ]['site_ids'][] = (int) $row->site_id;
				$plugin_totals[ $slug ]['sites_count']++;
			}
		}

		$failures[] = [
			'site_name'                => $row->site_name,
			'site_slug'                => $row->site_slug ?? '',
			'site_id'                  => (int) $row->site_id,
			'environment'              => $row->environment,
			'environment_id'           => (int) $row->environment_id,
			'home_url'                 => $details['home_url'] ?? '',
			'address'                  => $row->address ?? '',
			'username'                 => $row->username ?? '',
			'port'                     => $row->port ?? '',
			'modified_count'           => count( $modified ),
			'slugs_affected'           => array_keys( $slugs_on_env ),
			'plugin_checksum_details'  => $plugin_checksum,
		];
	}

	// Sort environments by mismatch count descending (worst offenders first).
	usort( $failures, function( $a, $b ) {
		return $b['modified_count'] <=> $a['modified_count'];
	} );

	// Sort plugin_totals by files_count descending and strip the temporary site_ids array.
	$plugin_totals = array_values( $plugin_totals );
	usort( $plugin_totals, function( $a, $b ) {
		return $b['files_count'] <=> $a['files_count'];
	} );
	foreach ( $plugin_totals as &$pt ) {
		unset( $pt['site_ids'] );
	}
	unset( $pt );

	return [
		'failures'      => $failures,
		'plugin_totals' => $plugin_totals,
	];
}

/**
 * REST endpoint: Run plugin-diff over SSH and return the unified diff.
 * Body params: site_slug, plugin_slug.
 */
function captaincore_plugin_diff_preview_func( WP_REST_Request $request ) {
	$site_slug   = sanitize_text_field( $request->get_param( 'site_slug' ) );
	$plugin_slug = sanitize_text_field( $request->get_param( 'plugin_slug' ) );
	$environment = strtolower( sanitize_text_field( $request->get_param( 'environment' ) ) );

	if ( empty( $site_slug ) || empty( $plugin_slug ) ) {
		return new WP_Error( 'missing_params', 'site_slug and plugin_slug are required', [ 'status' => 400 ] );
	}
	if ( ! preg_match( '/^[a-zA-Z0-9._-]+$/', $site_slug ) || ! preg_match( '/^[a-zA-Z0-9._-]+$/', $plugin_slug ) ) {
		return new WP_Error( 'invalid_params', 'site_slug and plugin_slug may only contain letters, numbers, dots, dashes, underscores', [ 'status' => 400 ] );
	}

	// Target staging explicitly when the failures row is for a staging
	// environment; captaincore ssh defaults to production otherwise.
	$target = $site_slug;
	if ( $environment === 'staging' ) {
		$target = "{$site_slug}-staging";
	}

	$command = "ssh {$target} --script=plugin-diff --plugin={$plugin_slug}";

	// Call the CaptainCore CLI server directly so we can surface HTTP errors
	// (e.g. 502 when the CLI server is down) instead of silently returning an
	// empty diff body.
	if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
		add_filter( 'https_ssl_verify', '__return_false' );
	}

	$url      = captaincore_cli_address() . '/run';
	$response = wp_remote_post(
		$url,
		[
			'timeout' => 300,
			'headers' => [
				'Content-Type' => 'application/json; charset=utf-8',
				'token'        => captaincore_get_cli_token(),
			],
			'body'        => json_encode( [ 'command' => $command ] ),
			'method'      => 'POST',
			'data_format' => 'body',
		]
	);

	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'cli_unreachable', 'CaptainCore CLI server unreachable: ' . $response->get_error_message(), [ 'status' => 502 ] );
	}

	$http_code = wp_remote_retrieve_response_code( $response );
	$body      = wp_remote_retrieve_response_message( $response );
	$diff      = wp_remote_retrieve_body( $response );

	if ( $http_code >= 400 ) {
		return new WP_Error(
			'cli_error',
			sprintf( 'CaptainCore CLI server returned HTTP %d %s', $http_code, $body ),
			[ 'status' => 502 ]
		);
	}

	return [
		'site_slug'   => $site_slug,
		'plugin_slug' => $plugin_slug,
		'diff'        => $diff,
	];
}

/**
 * REST endpoint: File manager for an environment, locked to the home directory.
 *
 * GET /environment/{id}/files?path=<relative>&action=list|view
 *
 * Dispatches `ssh <target> --script=file-manager` synchronously through the
 * CLI server. The requested path travels base64-encoded so spaces and shell
 * metacharacters can't break out of the command; containment (realpath under
 * the home directory, symlinks included) is enforced by the remote script on
 * the site itself.
 */
function captaincore_environment_files_func( WP_REST_Request $request ) {
	$environment_id = $request['id'];
	$path           = (string) $request->get_param( 'path' );
	$action         = $request->get_method() === 'DELETE' ? 'delete' : $request->get_param( 'action' );

	$environment = CaptainCore\Environments::get( $environment_id );
	if ( ! $environment ) {
		return new WP_Error( 'not_found', 'Environment not found.', [ 'status' => 404 ] );
	}

	$site = CaptainCore\Sites::get( $environment->site_id );
	if ( ! $site || ! captaincore_verify_permissions( $site->site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$target = $site->site;
	if ( strtolower( $environment->environment ) !== 'production' ) {
		$target = "{$target}-" . strtolower( $environment->environment );
	}
	if ( ! preg_match( '/^[a-zA-Z0-9._-]+$/', $target ) ) {
		return new WP_Error( 'invalid_target', 'Invalid site target.', [ 'status' => 400 ] );
	}

	$path_b64 = base64_encode( $path );
	$command  = "ssh {$target} --script=file-manager --action={$action} --path-b64={$path_b64}";

	if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
		add_filter( 'https_ssl_verify', '__return_false' );
	}

	$response = wp_remote_post(
		captaincore_cli_address() . '/run',
		[
			'timeout' => 120,
			'headers' => [
				'Content-Type' => 'application/json; charset=utf-8',
				'token'        => captaincore_get_cli_token(),
			],
			'body'        => json_encode( [ 'command' => $command ] ),
			'method'      => 'POST',
			'data_format' => 'body',
		]
	);

	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'cli_unreachable', 'CaptainCore CLI server unreachable: ' . $response->get_error_message(), [ 'status' => 502 ] );
	}
	if ( wp_remote_retrieve_response_code( $response ) >= 400 ) {
		return new WP_Error( 'cli_error', 'CaptainCore CLI server returned HTTP ' . wp_remote_retrieve_response_code( $response ), [ 'status' => 502 ] );
	}

	// The payload arrives base64-encoded in short wrapped lines between
	// markers — the dispatch server's line scanner caps at 64 KB/line, so one
	// long JSON line (big file view, huge directory) would hang the request.
	// Anything outside the markers is ssh/motd noise.
	$body = wp_remote_retrieve_body( $response );
	if ( ! preg_match( '/CC_FM_BEGIN\s+(.*?)\s*CC_FM_END/s', $body, $matches ) ) {
		return new WP_Error( 'fm_no_payload', 'No file listing returned: ' . substr( trim( $body ), 0, 300 ), [ 'status' => 502 ] );
	}
	$payload = json_decode( base64_decode( preg_replace( '/\s+/', '', $matches[1] ) ), true );
	if ( ! is_array( $payload ) ) {
		return new WP_Error( 'fm_bad_payload', 'Could not parse the file listing.', [ 'status' => 502 ] );
	}
	if ( ! empty( $payload['error'] ) ) {
		return new WP_Error( 'fm_remote_error', $payload['error'], [ 'status' => 400 ] );
	}

	// Audit trail for file reads and deletes — the home dir holds
	// wp-config.php, .env files, and backups, so contents reaching a browser
	// (same precedent as "Retrieved auth code") and destructive removals both
	// get a row. Listings stay unlogged: navigation + background cache
	// refreshes would be all noise.
	if ( $action === 'view' ) {
		$logged_path = ! empty( $payload['path'] ) ? $payload['path'] : $path;
		CaptainCore\ActivityLog::log(
			'viewed', 'file', $site->site_id, $site->name,
			"Viewed file {$logged_path} on {$site->name} ({$environment->environment})",
			[ 'path' => $logged_path, 'environment' => $environment->environment ],
			$site->customer_id ?? null
		);
	}
	if ( $action === 'delete' ) {
		$logged_path = ! empty( $payload['deleted'] ) ? $payload['deleted'] : $path;
		CaptainCore\ActivityLog::log(
			'deleted', 'file', $site->site_id, $site->name,
			"Deleted file {$logged_path} on {$site->name} ({$environment->environment})",
			[ 'path' => $logged_path, 'environment' => $environment->environment ],
			$site->customer_id ?? null
		);
	}

	return new WP_REST_Response( $payload, 200 );
}

/**
 * REST endpoint: Security threats summary from Security Finder vulnerability database.
 */
function captaincore_security_threats_func( WP_REST_Request $request ) {
	return CaptainCore\SecurityThreats::summary();
}

/**
 * REST endpoint: Find sites affected by a specific vulnerable component.
 */
function captaincore_security_threats_affected_sites_func( WP_REST_Request $request ) {
	$slug    = sanitize_text_field( $request->get_param( 'slug' ) );
	$version = sanitize_text_field( $request->get_param( 'version' ) );
	$type    = sanitize_text_field( $request->get_param( 'type' ) );

	$sites = CaptainCore\SecurityThreats::affected_sites( $slug, $version, $type );
	return array_map( function( $site ) {
		return [
			'site_id'        => (int) $site->site_id,
			'name'           => $site->name,
			'environment_id' => (int) $site->environment_id,
			'home_url'       => $site->home_url,
		];
	}, $sites );
}

/**
 * REST endpoint: Update tracking status for a security threat.
 */
function captaincore_security_threats_track_func( WP_REST_Request $request ) {
	$slug    = sanitize_text_field( $request->get_param( 'slug' ) );
	$version = sanitize_text_field( $request->get_param( 'version' ) );
	$type    = sanitize_text_field( $request->get_param( 'type' ) );
	$status  = sanitize_text_field( $request->get_param( 'status' ) );

	$valid_statuses = [ 'new', 'investigating', 'reported', 'resolved' ];
	if ( ! in_array( $status, $valid_statuses, true ) ) {
		return new WP_Error( 'invalid_status', 'Status must be one of: ' . implode( ', ', $valid_statuses ), [ 'status' => 400 ] );
	}

	return CaptainCore\SecurityThreats::track( $slug, $version, $type, $status );
}

/**
 * REST endpoint: Add a note to a tracked security threat.
 */
function captaincore_security_threats_note_func( WP_REST_Request $request ) {
	$slug    = sanitize_text_field( $request->get_param( 'slug' ) );
	$version = sanitize_text_field( $request->get_param( 'version' ) );
	$type    = sanitize_text_field( $request->get_param( 'type' ) );
	$note    = sanitize_textarea_field( $request->get_param( 'note' ) );

	if ( empty( $note ) ) {
		return new WP_Error( 'empty_note', 'Note cannot be empty.', [ 'status' => 400 ] );
	}

	return CaptainCore\SecurityThreats::add_note( $slug, $version, $type, $note );
}

/**
 * REST endpoint: Resolve a security threat and create process logs on affected sites.
 */
function captaincore_security_threats_resolve_func( WP_REST_Request $request ) {
	$slug    = sanitize_text_field( $request->get_param( 'slug' ) );
	$version = sanitize_text_field( $request->get_param( 'version' ) );
	$type    = sanitize_text_field( $request->get_param( 'type' ) );
	$note    = sanitize_textarea_field( $request->get_param( 'note' ) ?? '' );

	return CaptainCore\SecurityThreats::resolve( $slug, $version, $type, $note );
}

/**
 * REST endpoint: List all security audits. Admins see all; customers see their sites only.
 */
function captaincore_site_audits_list_func( WP_REST_Request $request ) {
	$all_audits = ( new CaptainCore\SiteAudits )->all( 'created_at', 'DESC' );
	$audits     = [];

	foreach ( $all_audits as $audit ) {
		if ( ! current_user_can( 'manage_options' ) && ! captaincore_verify_permissions( $audit->site_id ) ) {
			continue;
		}
		$site                = ( new CaptainCore\Sites )->get( $audit->site_id );
		$environment         = ( new CaptainCore\Environments )->get( $audit->environment_id );
		$audit->site_name    = $site ? $site->name : '';
		if ( empty( $audit->site_name ) && $environment && ! empty( $environment->home_url ) ) {
			$audit->site_name = preg_replace( '/^www\./', '', parse_url( $environment->home_url, PHP_URL_HOST ) ?: '' );
		}
		$audit->finding_counts = captaincore_site_audit_finding_counts( $audit->site_audit_id );
		$audits[] = $audit;
	}

	return $audits;
}

/**
 * Authorization helper for site-audit endpoints. Admins pass; otherwise the
 * caller must have permissions on the audit's underlying site. Returns bool.
 */
function captaincore_verify_audit_permissions( $audit_id ) {
	if ( current_user_can( 'manage_options' ) ) {
		return true;
	}
	$audit = ( new CaptainCore\SiteAudits )->get( intval( $audit_id ) );
	if ( empty( $audit ) ) {
		return false;
	}
	return captaincore_verify_permissions( $audit->site_id );
}

/**
 * Error for a site-audit write the database refused (a value longer than its
 * column under strict mode, for example). $wpdb signals that only through a
 * false/0 return, so without this the endpoints answer 200 with nothing saved.
 * The write routes are admin-only, so the database message is safe to return.
 */
function captaincore_site_audit_write_error( $what ) {
	global $wpdb;
	$detail = $wpdb->last_error ? ': ' . $wpdb->last_error : '.';
	return new WP_Error( 'save_failed', "Could not save the {$what}{$detail}", [ 'status' => 500 ] );
}

/**
 * The date a report is presented under, from an admin's `report_date` param
 * (YYYY-MM-DD, optionally with HH:MM:SS). It is stored as created_at, which
 * names the published file and heads the report, so an audit imported after
 * the work keeps the day it was done. Null when absent, WP_Error when invalid.
 */
function captaincore_site_audit_report_date( $value ) {
	if ( $value === null || $value === '' ) {
		return null;
	}
	$value = trim( (string) $value );
	foreach ( [ 'Y-m-d H:i:s', 'Y-m-d' ] as $format ) {
		$date = DateTime::createFromFormat( '!' . $format, $value );
		if ( $date && $date->format( $format ) === $value ) {
			return $date->format( 'Y-m-d H:i:s' );
		}
	}
	return new WP_Error( 'invalid_report_date', 'report_date must be YYYY-MM-DD or YYYY-MM-DD HH:MM:SS.', [ 'status' => 400 ] );
}

/**
 * REST endpoint: Create a new security audit.
 */
function captaincore_site_audits_create_func( WP_REST_Request $request ) {
	$params   = $request->get_json_params();
	$time_now = date( 'Y-m-d H:i:s' );

	// Only admins or users with permissions on the target site may create an audit for it.
	$site_id = intval( $params['site_id'] ?? 0 );
	if ( ! current_user_can( 'manage_options' ) && ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$report_date = current_user_can( 'manage_options' ) ? captaincore_site_audit_report_date( $params['report_date'] ?? null ) : null;
	if ( is_wp_error( $report_date ) ) {
		return $report_date;
	}

	$data = [
		'site_id'           => intval( $params['site_id'] ?? 0 ),
		'environment_id'    => intval( $params['environment_id'] ?? 0 ),
		'status'            => sanitize_text_field( $params['status'] ?? 'in_progress' ),
		'filesystem_status' => sanitize_text_field( $params['filesystem_status'] ?? '' ),
		'wp_version'        => sanitize_text_field( $params['wp_version'] ?? '' ),
		'php_version'       => sanitize_text_field( $params['php_version'] ?? '' ),
		'issues_count'      => intval( $params['issues_count'] ?? 0 ),
		'plugins_count'     => intval( $params['plugins_count'] ?? 0 ),
		'scan_checks'       => wp_json_encode( $params['scan_checks'] ?? [] ),
		'site_config'       => wp_json_encode( $params['site_config'] ?? [] ),
		'admin_accounts'    => wp_json_encode( $params['admin_accounts'] ?? [] ),
		'timeline_events'   => wp_json_encode( $params['timeline_events'] ?? [] ),
		'user_id'           => get_current_user_id(),
		'notes'             => sanitize_textarea_field( $params['notes'] ?? '' ),
		'report_type'       => sanitize_text_field( $params['report_type'] ?? 'security_audit' ),
		'dashboard_metrics' => wp_json_encode( $params['dashboard_metrics'] ?? null ),
		'summary'           => sanitize_textarea_field( $params['summary'] ?? '' ),
		'sections'          => wp_json_encode( $params['sections'] ?? null ),
		'report_title'      => sanitize_text_field( $params['report_title'] ?? '' ),
		'section_order'     => wp_json_encode( $params['section_order'] ?? null ),
		'created_at'        => $report_date ?? $time_now,
		'updated_at'        => $time_now,
	];

	$audit_id = ( new CaptainCore\SiteAudits )->insert( $data );
	if ( empty( $audit_id ) ) {
		return captaincore_site_audit_write_error( 'audit' );
	}
	return [ 'site_audit_id' => $audit_id ];
}

/**
 * REST endpoint: Get a single security audit with findings.
 */
function captaincore_site_audits_get_func( WP_REST_Request $request ) {
	$audit_id = intval( $request['id'] );
	$audit    = ( new CaptainCore\SiteAudit( $audit_id ) )->get();

	if ( ! $audit ) {
		return new WP_Error( 'not_found', 'Audit not found.', [ 'status' => 404 ] );
	}

	if ( ! current_user_can( 'manage_options' ) && ! captaincore_verify_permissions( $audit->site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	return $audit;
}

/**
 * REST endpoint: Update a security audit (checks, config, metrics, status, etc).
 */
function captaincore_site_audits_update_func( WP_REST_Request $request ) {
	$audit_id = intval( $request['id'] );
	$params   = $request->get_json_params();
	$time_now = date( 'Y-m-d H:i:s' );

	if ( ! captaincore_verify_audit_permissions( $audit_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$allowed = [ 'site_id', 'environment_id', 'status', 'filesystem_status', 'wp_version', 'php_version', 'issues_count', 'plugins_count', 'notes', 'report_type', 'summary', 'report_title' ];
	$json_fields = [ 'scan_checks', 'site_config', 'admin_accounts', 'timeline_events', 'dashboard_metrics', 'sections', 'section_order' ];

	// Only admins may re-point an audit at a different site/environment.
	if ( ! current_user_can( 'manage_options' ) ) {
		$allowed = array_values( array_diff( $allowed, [ 'site_id', 'environment_id' ] ) );
	}

	$data = [ 'updated_at' => $time_now ];

	if ( current_user_can( 'manage_options' ) ) {
		$report_date = captaincore_site_audit_report_date( $params['report_date'] ?? null );
		if ( is_wp_error( $report_date ) ) {
			return $report_date;
		}
		if ( $report_date ) {
			$data['created_at'] = $report_date;
		}
	}

	foreach ( $allowed as $field ) {
		if ( isset( $params[ $field ] ) ) {
			$data[ $field ] = is_int( $params[ $field ] ) ? intval( $params[ $field ] ) : sanitize_text_field( $params[ $field ] );
		}
	}

	foreach ( $json_fields as $field ) {
		if ( isset( $params[ $field ] ) ) {
			$data[ $field ] = wp_json_encode( $params[ $field ] );
		}
	}

	if ( isset( $params['status'] ) && in_array( $params['status'], [ 'clean', 'issues_found', 'compromised', 'remediated' ] ) ) {
		$data['completed_at'] = $time_now;
	}

	if ( ( new CaptainCore\SiteAudits )->update( $data, [ 'site_audit_id' => $audit_id ] ) === false ) {
		return captaincore_site_audit_write_error( 'audit' );
	}

	return ( new CaptainCore\SiteAudit( $audit_id ) )->get();
}

/**
 * REST endpoint: Render security audit as standalone HTML report.
 * Outputs raw HTML and exits — bypasses JSON encoding.
 */
function captaincore_site_audits_html_func( WP_REST_Request $request ) {
	$audit_id = intval( $request['id'] );
	$audit    = ( new CaptainCore\SiteAudits )->get( $audit_id );

	if ( ! $audit ) {
		return new WP_Error( 'not_found', 'Audit not found.', [ 'status' => 404 ] );
	}

	if ( ! current_user_can( 'manage_options' ) && ! captaincore_verify_permissions( $audit->site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$html = ( new CaptainCore\SiteAudit( $audit_id ) )->render_html();

	header( 'Content-Type: text/html; charset=UTF-8' );
	echo $html;
	exit;
}

/**
 * REST endpoint: Publish security audit as static HTML report.
 */
function captaincore_site_audits_publish_func( WP_REST_Request $request ) {
	$audit_id = intval( $request['id'] );
	$audit    = ( new CaptainCore\SiteAudits )->get( $audit_id );

	if ( ! $audit ) {
		return new WP_Error( 'not_found', 'Audit not found.', [ 'status' => 404 ] );
	}

	if ( ! current_user_can( 'manage_options' ) && ! captaincore_verify_permissions( $audit->site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$filename = ( new CaptainCore\SiteAudit( $audit_id ) )->publish();

	if ( ! $filename ) {
		return new WP_Error( 'publish_failed', 'Failed to publish report.', [ 'status' => 500 ] );
	}

	return [
		'report_path' => $filename,
		'report_url'  => home_url( '/reports/' . $filename ),
	];
}

/**
 * REST endpoint: Unpublish security audit (delete static HTML report).
 */
function captaincore_site_audits_unpublish_func( WP_REST_Request $request ) {
	$audit_id = intval( $request['id'] );
	$audit    = ( new CaptainCore\SiteAudits )->get( $audit_id );

	if ( ! $audit ) {
		return new WP_Error( 'not_found', 'Audit not found.', [ 'status' => 404 ] );
	}

	if ( ! current_user_can( 'manage_options' ) && ! captaincore_verify_permissions( $audit->site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$result = ( new CaptainCore\SiteAudit( $audit_id ) )->unpublish();

	if ( ! $result ) {
		return new WP_Error( 'not_found', 'No published report found.', [ 'status' => 404 ] );
	}

	return [ 'unpublished' => true ];
}

/**
 * REST endpoint: Customer-initiated audit request.
 * Creates a site_audits row with status='requested' and emails the admin.
 */
function captaincore_site_audits_request_func( WP_REST_Request $request ) {
	$params         = $request->get_json_params();
	$site_id        = intval( $params['site_id'] ?? 0 );
	$environment_id = intval( $params['environment_id'] ?? 0 );
	$report_type    = sanitize_text_field( $params['report_type'] ?? 'security_audit' );
	$notes          = sanitize_textarea_field( $params['notes'] ?? '' );

	$allowed_report_types = [ 'security_audit', 'malware_incident', 'performance_review', 'accessibility_audit', 'debug_report', 'incident_report' ];
	if ( ! in_array( $report_type, $allowed_report_types, true ) ) {
		return new WP_Error( 'invalid_report_type', 'Invalid report type.', [ 'status' => 400 ] );
	}

	if ( ! $site_id || ! $environment_id ) {
		return new WP_Error( 'missing_params', 'site_id and environment_id are required.', [ 'status' => 400 ] );
	}

	if ( ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$site = ( new CaptainCore\Sites )->get( $site_id );
	if ( ! $site ) {
		return new WP_Error( 'not_found', 'Site not found.', [ 'status' => 404 ] );
	}

	$environment = ( new CaptainCore\Environments )->get( $environment_id );
	if ( ! $environment || intval( $environment->site_id ) !== $site_id ) {
		return new WP_Error( 'invalid_environment', 'Environment does not belong to this site.', [ 'status' => 400 ] );
	}

	$existing = ( new CaptainCore\SiteAudits )->where( [
		'site_id'        => $site_id,
		'environment_id' => $environment_id,
		'status'         => 'requested',
	] );
	if ( ! empty( $existing ) ) {
		return new WP_Error( 'already_requested', 'An audit has already been requested for this environment.', [ 'status' => 400 ] );
	}

	$time_now = date( 'Y-m-d H:i:s' );
	$audit_id = ( new CaptainCore\SiteAudits )->insert( [
		'site_id'        => $site_id,
		'environment_id' => $environment_id,
		'status'         => 'requested',
		'report_type'    => $report_type,
		'notes'          => $notes,
		'user_id'        => get_current_user_id(),
		'created_at'     => $time_now,
		'updated_at'     => $time_now,
	] );

	$user = (object) ( new CaptainCore\User )->fetch();
	\CaptainCore\Mailer::send_site_audit_request( $site, $environment, $user, $report_type, $notes, true );

	$description = "Requested audit for {$site->name} ({$environment->environment})";
	CaptainCore\ActivityLog::log( 'requested_audit', 'site', $site_id, $site->name, $description, [], $site->customer_id ?? null );

	return [ 'site_audit_id' => $audit_id ];
}

/**
 * REST endpoint: Cancel a queued audit request.
 * Only the requesting user or an admin can cancel, and only while status='requested'.
 */
function captaincore_site_audits_cancel_func( WP_REST_Request $request ) {
	$audit_id = intval( $request['id'] );
	$audit    = ( new CaptainCore\SiteAudits )->get( $audit_id );

	if ( ! $audit ) {
		return new WP_Error( 'not_found', 'Audit not found.', [ 'status' => 404 ] );
	}

	if ( $audit->status !== 'requested' ) {
		return new WP_Error( 'not_cancellable', 'Only queued requests can be cancelled.', [ 'status' => 400 ] );
	}

	$is_admin     = current_user_can( 'manage_options' );
	$is_requester = intval( $audit->user_id ) === get_current_user_id();
	if ( ! $is_admin && ! $is_requester ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$site        = ( new CaptainCore\Sites )->get( $audit->site_id );
	$environment = ( new CaptainCore\Environments )->get( $audit->environment_id );

	( new CaptainCore\SiteAudits )->delete( $audit_id );

	if ( $site && $environment ) {
		$user = (object) ( new CaptainCore\User )->fetch();
		\CaptainCore\Mailer::send_site_audit_request( $site, $environment, $user, $audit->report_type, $audit->notes, false );

		$description = "Cancelled audit request for {$site->name} ({$environment->environment})";
		CaptainCore\ActivityLog::log( 'cancelled_audit', 'site', $audit->site_id, $site->name, $description, [], $site->customer_id ?? null );
	}

	return [ 'cancelled' => true, 'site_audit_id' => $audit_id ];
}

/**
 * REST endpoint: Delete a security audit and its findings.
 */
function captaincore_site_audits_delete_func( WP_REST_Request $request ) {
	$audit_id = intval( $request['id'] );
	$audit    = ( new CaptainCore\SiteAudits )->get( $audit_id );

	if ( ! $audit ) {
		return new WP_Error( 'not_found', 'Audit not found.', [ 'status' => 404 ] );
	}

	// Unpublish the report file if it exists.
	( new CaptainCore\SiteAudit( $audit_id ) )->unpublish();

	// Delete all findings for this audit.
	$findings = ( new CaptainCore\SiteAuditFindings )->where( [ 'site_audit_id' => $audit_id ] );
	foreach ( $findings as $finding ) {
		( new CaptainCore\SiteAuditFindings )->delete( $finding->site_audit_finding_id );
	}

	// Delete the audit record.
	( new CaptainCore\SiteAudits )->delete( $audit_id );

	return [ 'deleted' => true, 'site_audit_id' => $audit_id, 'findings_deleted' => count( $findings ) ];
}

/**
 * REST endpoint: Add a finding to a security audit.
 */
function captaincore_site_audits_add_finding_func( WP_REST_Request $request ) {
	$audit_id = intval( $request['id'] );
	$params   = $request->get_json_params();

	if ( ! captaincore_verify_audit_permissions( $audit_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$data = [
		'severity'       => sanitize_text_field( $params['severity'] ?? 'low' ),
		'status'         => sanitize_text_field( $params['status'] ?? 'open' ),
		'title'          => sanitize_text_field( $params['title'] ?? '' ),
		'description'    => wp_kses_post( $params['description'] ?? '' ),
		'evidence'       => wp_json_encode( $params['evidence'] ?? [] ),
		'recommendation' => sanitize_text_field( $params['recommendation'] ?? '' ),
		'resolution'     => wp_kses_post( $params['resolution'] ?? '' ),
	];

	if ( ! empty( $params['status'] ) && $params['status'] === 'resolved' ) {
		$data['resolved_at'] = date( 'Y-m-d H:i:s' );
	}

	$finding_id = ( new CaptainCore\SiteAudit( $audit_id ) )->add_finding( $data );
	if ( empty( $finding_id ) ) {
		return captaincore_site_audit_write_error( 'finding' );
	}
	return [ 'site_audit_finding_id' => $finding_id ];
}

/**
 * REST endpoint: Update or resolve a finding.
 */
function captaincore_site_audits_update_finding_func( WP_REST_Request $request ) {
	$audit_id   = intval( $request['id'] );
	$finding_id = intval( $request['finding_id'] );
	$params     = $request->get_json_params();
	$time_now   = date( 'Y-m-d H:i:s' );

	if ( ! captaincore_verify_audit_permissions( $audit_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	// The audit is authorized, the finding is not - confirm it belongs to that
	// audit before writing to it, as the delete peer does.
	$finding = ( new CaptainCore\SiteAuditFindings )->get( $finding_id );
	if ( empty( $finding ) || intval( $finding->site_audit_id ) !== $audit_id ) {
		return new WP_Error( 'not_found', 'Finding not found for this audit.', [ 'status' => 404 ] );
	}

	$resolving = ! empty( $params['status'] ) && $params['status'] === 'resolved';

	// Apply general field updates first so title/description/severity/etc. are
	// persisted whether or not the caller is also flipping status to resolved.
	$allowed = [ 'severity', 'status', 'title', 'description', 'recommendation', 'resolution' ];
	$data    = [ 'updated_at' => $time_now ];

	foreach ( $allowed as $field ) {
		if ( isset( $params[ $field ] ) ) {
			if ( $field === 'description' || $field === 'resolution' ) {
				$data[ $field ] = wp_kses_post( $params[ $field ] );
			} else {
				$data[ $field ] = sanitize_text_field( $params[ $field ] );
			}
		}
	}

	if ( isset( $params['evidence'] ) ) {
		$data['evidence'] = wp_json_encode( $params['evidence'] );
	}

	if ( count( $data ) > 1 ) {
		if ( ( new CaptainCore\SiteAuditFindings )->update( $data, [ 'site_audit_finding_id' => $finding_id ] ) === false ) {
			return captaincore_site_audit_write_error( 'finding' );
		}
	}

	// If the caller is resolving, also stamp resolved_at and trigger the
	// audit-level remediation check.
	if ( $resolving ) {
		$resolution = wp_kses_post( $params['resolution'] ?? '' );
		if ( ! ( new CaptainCore\SiteAudit( $audit_id ) )->resolve_finding( $finding_id, $resolution ) ) {
			return captaincore_site_audit_write_error( 'finding' );
		}
	}

	return ( new CaptainCore\SiteAuditFindings )->get( $finding_id );
}

/**
 * REST endpoint: Delete a finding from a site audit.
 */
function captaincore_site_audits_delete_finding_func( WP_REST_Request $request ) {
	$audit_id   = intval( $request['id'] );
	$finding_id = intval( $request['finding_id'] );

	if ( ! captaincore_verify_audit_permissions( $audit_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$finding = ( new CaptainCore\SiteAuditFindings )->get( $finding_id );
	if ( empty( $finding ) || intval( $finding->site_audit_id ) !== $audit_id ) {
		return new WP_Error( 'not_found', 'Finding not found for this audit.', [ 'status' => 404 ] );
	}

	CaptainCore\SiteAuditFindings::delete( $finding_id );

	return [ 'deleted' => true, 'site_audit_finding_id' => $finding_id ];
}

/**
 * REST endpoint: List security audits for a specific site.
 */
function captaincore_sites_site_audits_func( WP_REST_Request $request ) {
	$site_id = intval( $request['id'] );

	if ( ! current_user_can( 'manage_options' ) && ! captaincore_verify_permissions( $site_id ) ) {
		return new WP_Error( 'permission_denied', 'Permission denied.', [ 'status' => 403 ] );
	}

	$audits = ( new CaptainCore\SiteAudits )->where( [ 'site_id' => $site_id ] );
	foreach ( $audits as &$audit ) {
		$audit->finding_counts = captaincore_site_audit_finding_counts( $audit->site_audit_id );
	}

	return $audits;
}

/**
 * Helper: Get finding severity counts for an audit.
 */
function captaincore_site_audit_finding_counts( $audit_id ) {
	$findings = ( new CaptainCore\SiteAuditFindings )->where( [ 'site_audit_id' => $audit_id ] );
	$counts   = [ 'critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'open' => 0, 'resolved' => 0, 'total' => count( $findings ) ];
	foreach ( $findings as $f ) {
		if ( isset( $counts[ $f->severity ] ) ) {
			$counts[ $f->severity ]++;
		}
		if ( $f->status === 'open' ) {
			$counts['open']++;
		} elseif ( $f->status === 'resolved' ) {
			$counts['resolved']++;
		}
	}
	return $counts;
}

/**
 * REST endpoint: Fleet security coverage metrics based on content hashes.
 */
function captaincore_security_coverage_func( WP_REST_Request $request ) {
	global $wpdb;

	$env_table    = "{$wpdb->prefix}captaincore_environments";
	$sites_table  = "{$wpdb->prefix}captaincore_sites";

	// Gather all active production environments
	$environments = $wpdb->get_results( "
		SELECT e.plugins, e.themes, e.details
		FROM {$env_table} e
		JOIN {$sites_table} s ON e.site_id = s.site_id
		WHERE s.status = 'active'
		  AND s.provider IS NOT NULL
		  AND e.environment = 'Production'
		  AND e.plugins IS NOT NULL
	" );

	$hashes     = [ 'plugin' => [], 'theme' => [], 'mu_plugin' => [], 'file' => [] ];
	$no_hash    = [ 'plugin' => 0, 'theme' => 0 ];
	$total_sites = count( $environments );

	foreach ( $environments as $env ) {
		// Plugins
		$plugins = json_decode( $env->plugins );
		if ( is_array( $plugins ) ) {
			foreach ( $plugins as $p ) {
				if ( $p->status !== 'active' ) continue;
				$hash = $p->hash ?? '';
				if ( $hash ) {
					$hashes['plugin'][ $hash ] = true;
				} else {
					$no_hash['plugin']++;
				}
			}
		}

		// Themes
		$themes = json_decode( $env->themes );
		if ( is_array( $themes ) ) {
			foreach ( $themes as $t ) {
				if ( $t->status !== 'active' ) continue;
				$hash = $t->hash ?? '';
				if ( $hash ) {
					$hashes['theme'][ $hash ] = true;
				} else {
					$no_hash['theme']++;
				}
			}
		}

		// Per-component mu-plugin hashes
		$details = json_decode( $env->details );
		if ( ! empty( $details->mu_plugins ) && is_array( $details->mu_plugins ) ) {
			foreach ( $details->mu_plugins as $mu ) {
				if ( ! empty( $mu->hash ) ) {
					$hashes['mu_plugin'][ $mu->hash ] = true;
				}
			}
		}

		// Loose file hashes (core extra/modified + wp-content PHP files)
		foreach ( [ 'core_file_hashes', 'loose_file_hashes' ] as $hash_key ) {
			if ( ! empty( $details->$hash_key ) ) {
				foreach ( $details->$hash_key as $path => $hash ) {
					$hashes['file'][ $hash ] = true;
				}
			}
		}
	}

	// Check which hashes have been audited (single batch query)
	$audited = [ 'plugin' => 0, 'theme' => 0, 'mu_plugin' => 0, 'file' => 0 ];
	$total   = [ 'plugin' => count( $hashes['plugin'] ), 'theme' => count( $hashes['theme'] ), 'mu_plugin' => count( $hashes['mu_plugin'] ), 'file' => count( $hashes['file'] ) ];

	$all_hashes = array_merge(
		array_keys( $hashes['plugin'] ),
		array_keys( $hashes['theme'] ),
		array_keys( $hashes['mu_plugin'] ),
		array_keys( $hashes['file'] )
	);

	// Audited-hash lookup comes from findings.wpregistry.io via RegistryClient
	// (5-min transient cache, keyed per path). Union all four type manifests
	// so a hash audited under a different component_type than the fleet's
	// classification still counts as covered.
	$audited_set = [];
	if ( ! empty( $all_hashes ) && CaptainCore\RegistryClient::ready() ) {
		$needed = array_flip( $all_hashes );
		foreach ( [ 'plugins', 'themes', 'mu-plugins', 'files' ] as $endpoint ) {
			$manifest = CaptainCore\RegistryClient::manifest( $endpoint );
			foreach ( array_keys( $manifest ) as $hash ) {
				if ( isset( $needed[ $hash ] ) ) {
					$audited_set[ $hash ] = true;
				}
			}
		}
	}

	foreach ( [ 'plugin', 'theme', 'mu_plugin', 'file' ] as $type ) {
		foreach ( array_keys( $hashes[ $type ] ) as $hash ) {
			if ( isset( $audited_set[ $hash ] ) ) {
				$audited[ $type ]++;
			}
		}
	}

	$total_unique  = $total['plugin'] + $total['theme'] + $total['mu_plugin'] + $total['file'];
	$total_audited = $audited['plugin'] + $audited['theme'] + $audited['mu_plugin'] + $audited['file'];

	return [
		'total_sites'         => $total_sites,
		'total_unique_hashes' => $total_unique,
		'audited_hashes'      => $total_audited,
		'unaudited_hashes'    => $total_unique - $total_audited,
		'coverage_pct'        => $total_unique > 0 ? round( ( $total_audited / $total_unique ) * 100, 1 ) : 0,
		'without_hashes'      => $no_hash,
		'by_type' => [
			'plugins'    => [ 'unique_hashes' => $total['plugin'],    'audited' => $audited['plugin'] ],
			'themes'     => [ 'unique_hashes' => $total['theme'],     'audited' => $audited['theme'] ],
			'mu_plugins' => [ 'unique_hashes' => $total['mu_plugin'], 'audited' => $audited['mu_plugin'] ],
			'files'      => [ 'unique_hashes' => $total['file'],      'audited' => $audited['file'] ],
		],
	];
}

/**
 * REST endpoint: Fleet coverage map — one row per plugin (or theme) slug.
 *
 * Every active production environment contributes its installed components.
 * Rows aggregate by slug: how many sites carry it, which content hashes those
 * installs resolve to, and what the registry says about each hash. A slug's
 * cell color is the WORST verdict among its audited builds (malware > critical
 * > high > medium > low > clean); a slug with no audited build is unaudited.
 *
 * Admin projection on purpose: this route is manage_options-gated, so
 * embargoed findings count toward the verdict here even though the customer
 * Registry tab hides them.
 *
 * Nulled and malware-flagged builds NEVER set the verdict. A nulled copy on
 * one site says something about that site, not about the plugin, so the cell
 * color comes from the legitimate builds only (same rule as the registry's
 * public rollup). Flagged variants ride along as their own signal: how many
 * sites run one, and which hash, so the map can ring the cell and the dialog
 * can open the flagged build on request.
 *
 * Row layout (positional, to keep ~10k rows small on the wire):
 *   0 rank, 1 slug, 2 name, 3 sites, 4 active sites, 5 status, 6 findings,
 *   7 audited builds, 8 total builds, 9 primary hash, 10 primary version,
 *   11 sites on a flagged (nulled/malware) build, 12 sites on an audited
 *   build, 13 top versions on the fleet (most installed first, capped at 6),
 *   14 distinct versions, 15 sites on the primary hash, 16 most-installed
 *   flagged hash, 17 flagged builds
 */
function captaincore_security_coverage_map_func( WP_REST_Request $request ) {
	global $wpdb;

	$type = $request->get_param( 'type' ) === 'theme' ? 'theme' : 'plugin';
	$key  = "captaincore_security_coverage_map_v2_{$type}";
	if ( ! $request->get_param( 'refresh' ) ) {
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			$cached['cached'] = true;
			return $cached;
		}
	}

	$env_table   = "{$wpdb->prefix}captaincore_environments";
	$sites_table = "{$wpdb->prefix}captaincore_sites";
	$column      = $type === 'theme' ? 'themes' : 'plugins';

	$environments = $wpdb->get_results( "
		SELECT e.{$column} AS components
		FROM {$env_table} e
		JOIN {$sites_table} s ON e.site_id = s.site_id
		WHERE s.status = 'active'
		  AND s.provider IS NOT NULL
		  AND e.environment = 'Production'
		  AND e.{$column} IS NOT NULL
	" );

	// slug → aggregate
	$slugs = [];
	foreach ( $environments as $env ) {
		$components = json_decode( $env->components );
		if ( ! is_array( $components ) ) {
			continue;
		}
		// A site lists a slug once, even if the payload repeats it.
		$seen = [];
		foreach ( $components as $c ) {
			$slug = isset( $c->name ) ? (string) $c->name : '';
			if ( $slug === '' || isset( $seen[ $slug ] ) ) {
				continue;
			}
			$seen[ $slug ] = true;
			if ( ! isset( $slugs[ $slug ] ) ) {
				$slugs[ $slug ] = [
					'slug'     => $slug,
					'name'     => '',
					'sites'    => 0,
					'active'   => 0,
					'versions' => [],
					'hashes'   => [],
				];
			}
			$row = &$slugs[ $slug ];
			$row['sites']++;
			$status = isset( $c->status ) ? (string) $c->status : '';
			if ( $status !== 'inactive' ) {
				$row['active']++;
			}
			$title = isset( $c->title ) && $c->title !== '' ? html_entity_decode( (string) $c->title ) : '';
			if ( $title !== '' && $row['name'] === '' ) {
				$row['name'] = $title;
			}
			$version = isset( $c->version ) ? (string) $c->version : '';
			if ( $version !== '' ) {
				$row['versions'][ $version ] = ( $row['versions'][ $version ] ?? 0 ) + 1;
			}
			$hash = isset( $c->hash ) ? strtolower( (string) $c->hash ) : '';
			if ( $hash !== '' ) {
				if ( ! isset( $row['hashes'][ $hash ] ) ) {
					$row['hashes'][ $hash ] = [ 'version' => $version, 'sites' => 0 ];
				}
				$row['hashes'][ $hash ]['sites']++;
			}
			unset( $row );
		}
	}

	// Registry verdict per hash. Union all four manifests: a plugin recorded on
	// the fleet may be audited as an mu-plugin (or vice versa) on the registry.
	$manifest = [];
	if ( ! empty( $slugs ) && CaptainCore\RegistryClient::ready() ) {
		foreach ( [ 'plugins', 'themes', 'mu-plugins', 'files' ] as $endpoint ) {
			foreach ( CaptainCore\RegistryClient::manifest( $endpoint, '', false ) as $hash => $entry ) {
				$hash = strtolower( (string) $hash );
				if ( ! isset( $manifest[ $hash ] ) ) {
					$manifest[ $hash ] = (array) $entry;
				}
			}
		}
	}

	$rank_of = [ 'critical' => 1, 'high' => 2, 'medium' => 3, 'low' => 4, 'clean' => 5 ];
	$tiers   = [ 'clean' => 0, 'low' => 0, 'medium' => 0, 'high' => 0, 'critical' => 0, 'unaudited' => 0 ];
	$rows    = [];
	$installs_total   = 0;
	$installs_audited = 0;
	$slugs_audited    = 0;
	$malware_slugs    = 0;
	$malware_sites_total = 0;

	foreach ( $slugs as $slug => $row ) {
		$audited_builds = 0;
		$audited_sites  = 0;
		$best           = null; // the worst verdict wins the cell
		$best_rank      = 99;
		$best_sites     = -1;
		$best_hash      = '';
		$malware_builds = 0;
		$malware_sites  = 0;
		$malware_hash   = '';
		$malware_top    = -1;
		foreach ( $row['hashes'] as $hash => $h ) {
			$entry = $manifest[ $hash ] ?? null;
			if ( $entry === null ) {
				continue;
			}
			$audited_builds++;
			$audited_sites += $h['sites'];
			if ( ! empty( $entry['malware'] ) ) {
				$malware_builds++;
				$malware_sites += $h['sites'];
				if ( $h['sites'] > $malware_top ) {
					$malware_top  = $h['sites'];
					$malware_hash = $hash;
				}
				continue;
			}
			$status = $entry['status'] ?? 'clean';
			$r      = $rank_of[ $status ] ?? 5;
			if ( $r < $best_rank || ( $r === $best_rank && $h['sites'] > $best_sites ) ) {
				$best_rank  = $r;
				$best_sites = $h['sites'];
				$best       = $entry;
				$best_hash  = $hash;
			}
		}
		// Unaudited slug: still hand the client its most-installed hash so the
		// dialog can deep-link the build on WP Registry.
		if ( $best_hash === '' ) {
			$top = -1;
			foreach ( $row['hashes'] as $hash => $h ) {
				if ( $h['sites'] > $top ) {
					$top       = $h['sites'];
					$best_hash = $hash;
				}
			}
		}

		$status = $best === null ? 'unaudited' : ( $best['status'] ?? 'clean' );
		if ( ! isset( $tiers[ $status ] ) ) {
			$status = 'clean';
		}
		$tiers[ $status ]++;
		if ( $best !== null ) {
			$slugs_audited++;
		}
		if ( $malware_builds > 0 ) {
			$malware_slugs++;
			$malware_sites_total += $malware_sites;
		}
		$installs_total   += $row['sites'];
		$installs_audited += $audited_sites;

		arsort( $row['versions'] );
		$rows[] = [
			0,
			$slug,
			$row['name'] !== '' ? $row['name'] : $slug,
			$row['sites'],
			$row['active'],
			$status,
			$best !== null ? (int) ( $best['findings'] ?? 0 ) : 0,
			$audited_builds,
			count( $row['hashes'] ),
			$best_hash,
			$best_hash !== '' ? ( $row['hashes'][ $best_hash ]['version'] ?? '' ) : '',
			$malware_sites,
			$audited_sites,
			array_slice( array_keys( $row['versions'] ), 0, 6 ),
			count( $row['versions'] ),
			$best_hash !== '' ? (int) $row['hashes'][ $best_hash ]['sites'] : 0,
			$malware_hash,
			$malware_builds,
		];
	}

	usort( $rows, function ( $a, $b ) {
		if ( $a[3] !== $b[3] ) {
			return $b[3] - $a[3];
		}
		return strcmp( $a[1], $b[1] );
	} );
	foreach ( $rows as $i => &$r ) {
		$r[0] = $i + 1;
	}
	unset( $r );

	$result = [
		'type'      => $type,
		'generated' => gmdate( 'c' ),
		'cached'    => false,
		'registry'  => CaptainCore\RegistryClient::ready(),
		'summary'   => [
			'total'            => count( $rows ),
			'audited'          => $slugs_audited,
			'unaudited'        => count( $rows ) - $slugs_audited,
			'malware'          => $malware_slugs,
			'malware_sites'    => $malware_sites_total,
			'installs_total'   => $installs_total,
			'installs_audited' => $installs_audited,
			'weighted_pct'     => $installs_total > 0 ? round( $installs_audited * 100 / $installs_total, 1 ) : 0,
			'sites'            => count( $environments ),
			'tiers'            => $tiers,
		],
		'rows'      => $rows,
	];
	set_transient( $key, $result, 10 * MINUTE_IN_SECONDS );
	return $result;
}

/**
 * REST endpoint: Findings for one content hash, for the fleet coverage map.
 *
 * Admin projection — embargoed findings are included, so this must stay
 * behind manage_options. The customer-facing per-site route
 * (captaincore_site_audit_coverage_findings_func) is the public twin.
 */
function captaincore_security_coverage_hash_func( WP_REST_Request $request ) {
	$hash   = strtolower( (string) $request['hash'] );
	$detail = CaptainCore\SiteAuditCoverage::findings_by_hash( $hash, false );
	if ( ! $detail ) {
		return [
			'hash'     => $hash,
			'status'   => 'unaudited',
			'findings' => [],
		];
	}
	return $detail;
}

/**
 * REST endpoint: Un-audited component hashes across the fleet.
 */
function captaincore_component_queue_func( WP_REST_Request $request ) {
	$limit        = (int) ( $request->get_param( 'limit' ) ?: 30 );
	$group_by     = $request->get_param( 'group_by' ) ?: '';
	$filter_model = sanitize_text_field( $request->get_param( 'model' ) ?: '' );
	$sites_data   = CaptainCore\ComponentQueueCLI::gather_sites();

	$hash_map = [];
	$no_hash  = [];

	foreach ( $sites_data as $site ) {
		$ssh = '';
		if ( ! empty( $site->address ) && ! empty( $site->username ) ) {
			$ssh = "{$site->username}@{$site->address}";
			if ( ! empty( $site->port ) && $site->port !== '22' ) {
				$ssh .= " -p {$site->port}";
			}
		}
		$home_directory = '';
		if ( ! empty( $site->home_directory ) ) {
			$home_directory = $site->home_directory;
		}

		$components = CaptainCore\ComponentQueueCLI::extract_components( $site );
		foreach ( $components as $comp ) {
			$hash = $comp['hash'] ?? '';
			if ( $hash ) {
				if ( ! isset( $hash_map[ $hash ] ) ) {
					$hash_map[ $hash ] = array_merge( $comp, [
						'sites'          => 0,
						'source_ssh'     => $ssh,
						'home_directory' => $home_directory,
					] );
				}
				$hash_map[ $hash ]['sites']++;
			} else {
				$key = "{$comp['type']}|{$comp['slug']}|{$comp['version']}";
				if ( ! isset( $no_hash[ $key ] ) ) {
					$no_hash[ $key ] = array_merge( $comp, [
						'sites'          => 0,
						'source_ssh'     => $ssh,
						'home_directory' => $home_directory,
					] );
				}
				$no_hash[ $key ]['sites']++;
			}
		}
	}

	$all = array_merge( array_values( $hash_map ), array_values( $no_hash ) );

	// Filter by component type if specified — applied before annotation so the
	// manifest fetch doesn't have to walk every type.
	$filter_type = sanitize_text_field( $request->get_param( 'type' ) ?: '' );
	if ( $filter_type ) {
		$all = array_values( array_filter( $all, function ( $item ) use ( $filter_type ) {
			return ( $item['type'] ?? '' ) === $filter_type;
		} ) );
	}

	// Two-key sort: tier ASC (0 = never audited surfaces first, 1 = audited by
	// another model loops back), then sites DESC within each tier.
	$tier_then_sites = function ( $a, $b ) {
		$at = (int) ( $a['audit_tier'] ?? $a['_audit_tier'] ?? 0 );
		$bt = (int) ( $b['audit_tier'] ?? $b['_audit_tier'] ?? 0 );
		if ( $at !== $bt ) {
			return $at - $bt;
		}
		return ( $b['sites'] ?? 0 ) - ( $a['sites'] ?? 0 );
	};

	// Slug-latest grouping (customer-safety mode): one row per slug representing
	// the LATEST version in the fleet, only when that latest version still has
	// surfaceable work under the policy. Operates on the full annotated fleet so
	// it picks each slug's real latest — never loops back to an older version
	// just because the newer one is already audited.
	if ( $group_by === 'slug-latest' ) {
		$annotated  = CaptainCore\ComponentQueueCLI::annotate_tiers( $all, $filter_model );
		$slug_queue = CaptainCore\ComponentQueueCLI::build_slug_latest_queue( $annotated, $filter_model );
		usort( $slug_queue, $tier_then_sites );
		return array_slice( $slug_queue, 0, $limit );
	}

	$unaudited = CaptainCore\ComponentQueueCLI::filter_unaudited( $all, $filter_model );

	// Version grouping: aggregate by slug+version, sum sites, count distinct hashes
	if ( $group_by === 'version' ) {
		$unaudited_by_hash = [];
		foreach ( $unaudited as $item ) {
			if ( ! empty( $item['hash'] ) ) {
				$unaudited_by_hash[ $item['hash'] ] = $item;
			}
		}
		$version_queue = CaptainCore\ComponentQueueCLI::build_version_queue( $unaudited_by_hash );
		usort( $version_queue, $tier_then_sites );
		return array_slice( $version_queue, 0, $limit );
	}

	usort( $unaudited, $tier_then_sites );
	return array_slice( $unaudited, 0, $limit );
}

/**
 * Build the update-before-audit queue (heavy: walks every production site),
 * resolves each component's update target, sorts (needs-update first, then
 * sites), and caches the result. Intended to run from WP-CLI on a schedule
 * (`wp captaincore update-queue`), not inline on a web request. When
 * $live_wporg is true it performs live api.wordpress.org lookups for the
 * published-latest versions (safe under CLI — no request-timeout pressure);
 * otherwise it overlays only already-cached wp.org versions.
 */
function captaincore_build_update_queue_data( $live_wporg = false ) {
	$sites_data = CaptainCore\ComponentQueueCLI::gather_sites();

	$hash_map = [];
	$no_hash  = [];
	foreach ( $sites_data as $site ) {
		$ssh = '';
		if ( ! empty( $site->address ) && ! empty( $site->username ) ) {
			$ssh = "{$site->username}@{$site->address}";
			if ( ! empty( $site->port ) && $site->port !== '22' ) {
				$ssh .= " -p {$site->port}";
			}
		}
		$components = CaptainCore\ComponentQueueCLI::extract_components( $site );
		foreach ( $components as $comp ) {
			$hash = $comp['hash'] ?? '';
			if ( $hash ) {
				if ( ! isset( $hash_map[ $hash ] ) ) {
					$hash_map[ $hash ] = array_merge( $comp, [ 'sites' => 0 ] );
				}
				$hash_map[ $hash ]['sites']++;
			} else {
				$key = "{$comp['type']}|{$comp['slug']}|{$comp['version']}";
				if ( ! isset( $no_hash[ $key ] ) ) {
					$no_hash[ $key ] = array_merge( $comp, [ 'sites' => 0 ] );
				}
				$no_hash[ $key ]['sites']++;
			}
		}
	}

	$all       = array_merge( array_values( $hash_map ), array_values( $no_hash ) );
	$annotated = CaptainCore\ComponentQueueCLI::annotate_tiers( $all, '' );
	$items     = CaptainCore\ComponentQueueCLI::build_update_queue( $annotated, (bool) $live_wporg );

	// Needs-update first, then most sites, then alphabetical.
	usort( $items, function ( $a, $b ) {
		if ( $a['needs_update'] !== $b['needs_update'] ) {
			return $a['needs_update'] ? -1 : 1;
		}
		if ( $a['sites'] !== $b['sites'] ) {
			return $b['sites'] - $a['sites'];
		}
		return strcmp( $a['slug'], $b['slug'] );
	} );

	$needs_update = 0;
	foreach ( $items as $it ) {
		if ( $it['needs_update'] ) {
			$needs_update++;
		}
	}

	$data = [
		'generated_at'   => gmdate( 'c' ),
		'count'          => count( $items ),
		'needs_update'   => $needs_update,
		'items'          => $items,
	];
	set_transient( 'cc_update_queue', $data, 25 * HOUR_IN_SECONDS );
	return $data;
}

/**
 * REST: GET /update-queue — return the cached update-before-audit queue. The
 * heavy build (fleet walk + wp.org lookups) runs from WP-CLI on a schedule
 * (`wp captaincore update-queue`); this endpoint never builds inline so web
 * requests stay fast. `not_built` is true until the scheduled job first runs.
 */
function captaincore_update_queue_func( WP_REST_Request $request ) {
	$data = get_transient( 'cc_update_queue' );
	if ( $data === false || ! is_array( $data ) ) {
		return [
			'generated_at' => null,
			'count'        => 0,
			'needs_update' => 0,
			'items'        => [],
			'not_built'    => true,
		];
	}
	$data['not_built'] = false;
	return $data;
}

/**
 * WP-Cron fallback for the update queue. `wp captaincore update-queue` from
 * system cron is the primary builder, but nothing schedules it on a new
 * install, so pending updates never appeared anywhere. This builds the queue
 * only when that command has not run in the last 48 hours and the cache is
 * missing or over 20 hours old (it expires after 25), so an install with the
 * system cron in place never builds here. It is for small installs: the build
 * makes one wp.org lookup per component, and a fleet of thousands of sites
 * takes far longer than a web request may run, so past 300 active sites
 * (filter: captaincore_update_queue_fallback_max_sites) the system cron is
 * required.
 */
function captaincore_update_queue_fallback() {
	global $wpdb;
	if ( (int) get_option( 'captaincore_update_queue_cli_at', 0 ) > time() - 2 * DAY_IN_SECONDS ) {
		return;
	}
	$max_sites = (int) apply_filters( 'captaincore_update_queue_fallback_max_sites', 300 );
	if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->base_prefix}captaincore_sites WHERE status = 'active'" ) > $max_sites ) {
		return;
	}
	$data = get_transient( 'cc_update_queue' );
	if ( is_array( $data ) && ! empty( $data['generated_at'] ) && strtotime( $data['generated_at'] ) > time() - 20 * HOUR_IN_SECONDS ) {
		return;
	}
	if ( get_transient( 'cc_update_queue_building' ) ) {
		return;
	}
	set_transient( 'cc_update_queue_building', 1, HOUR_IN_SECONDS );
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 600 );
	}
	wp_raise_memory_limit( 'cron' );
	captaincore_build_update_queue_data( true );
	delete_transient( 'cc_update_queue_building' );
}
add_action( 'captaincore_update_queue_fallback', 'captaincore_update_queue_fallback' );

/**
 * REST: POST /update-queue/run — dispatch a fleet update for one component via
 * `captaincore drift --steer` (the only slug-scoped fleet updater; converges
 * drifted sites to the latest build present in the fleet). Returns a job token.
 */
function captaincore_update_queue_run_func( WP_REST_Request $request ) {
	$slug   = sanitize_text_field( (string) $request->get_param( 'slug' ) );
	$type   = sanitize_text_field( (string) $request->get_param( 'type' ) );
	$target = sanitize_text_field( (string) $request->get_param( 'target' ) );

	if ( $slug === '' || ( $type !== 'plugin' && $type !== 'theme' ) ) {
		return new WP_Error( 'invalid_request', 'A valid slug and type (plugin|theme) are required.', [ 'status' => 400 ] );
	}

	$flag = $type === 'theme' ? '--theme' : '--plugin';
	// Array form = exec'd verbatim by the CLI server (no shell, no injection).
	// Always pass an explicit --target: the fleet's raw max version may be a
	// bogus pin (9999/99999999/etc.), so we steer to the version resolved
	// client-side from wp.org (or the fleet's newest multi-site build).
	$argv = [ 'drift', '--steer', $flag, $slug, '--force', '--json' ];
	if ( $target !== '' ) {
		$argv[] = '--target';
		$argv[] = $target;
	}
	$result = CaptainCore\Run::background_task( $argv );

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	// Steering runs async on the fleet; the cached queue refreshes on the next
	// scheduled `wp captaincore update-queue` run. Leave the cache in place so
	// the table doesn't empty — the row is shown "updating" client-side.
	return $result; // [ status => queued, token => ... ]
}

/**
 * REST endpoint: All distinct hashes for a slug+version across the fleet.
 */
function captaincore_component_hashes_func( WP_REST_Request $request ) {
	$slug    = sanitize_text_field( $request->get_param( 'slug' ) ?: '' );
	$version = sanitize_text_field( $request->get_param( 'version' ) ?: '' );
	$type    = sanitize_text_field( $request->get_param( 'type' ) ?: 'plugin' );

	if ( empty( $slug ) ) {
		return new WP_Error( 'missing_slug', 'slug parameter is required.', [ 'status' => 400 ] );
	}

	$hashes = CaptainCore\ComponentQueueCLI::get_hashes_for_version( $slug, $version, $type );

	return [
		'slug'    => $slug,
		'version' => $version,
		'type'    => $type,
		'hashes'  => $hashes,
		'count'   => count( $hashes ),
	];
}

/**
 * Get unique must-use plugin slugs across the fleet (internal helper, not a REST endpoint).
 */
function captaincore_fleet_mu_slugs_func(): array {
	global $wpdb;
	$env_table   = "{$wpdb->prefix}captaincore_environments";
	$sites_table = "{$wpdb->prefix}captaincore_sites";

	$rows = $wpdb->get_col( "
		SELECT DISTINCT plugins FROM {$env_table} e
		JOIN {$sites_table} s ON e.site_id = s.site_id
		WHERE s.status = 'active' AND e.environment = 'Production' AND e.plugins IS NOT NULL
	" );

	$slugs = [];
	foreach ( $rows as $json ) {
		$plugins = json_decode( $json );
		if ( ! is_array( $plugins ) ) continue;
		foreach ( $plugins as $p ) {
			if ( $p->status === 'must-use' && ! empty( $p->name ) ) {
				$slugs[ $p->name ] = true;
			}
		}
	}

	return array_keys( $slugs );
}

/**
 * REST endpoint: Live environments matching a component by slug (and optionally hash).
 *
 * Returns array of sites currently running the specified component,
 * queried from live captaincore_environments data.
 */
function captaincore_component_sites_func( WP_REST_Request $request ) {
	$slug = sanitize_text_field( $request->get_param( 'slug' ) ?: '' );
	$type = sanitize_text_field( $request->get_param( 'type' ) ?: '' );
	$hash = sanitize_text_field( $request->get_param( 'hash' ) ?: '' );

	if ( empty( $slug ) ) {
		return new WP_Error( 'missing_slug', 'slug parameter is required.', [ 'status' => 400 ] );
	}

	$sites_data = CaptainCore\ComponentQueueCLI::gather_sites();
	$results    = [];

	foreach ( $sites_data as $site ) {
		// File-type components: search details JSON for matching path+hash
		if ( $type === 'file' ) {
			$details = json_decode( $site->details ?? '' );
			if ( ! $details ) {
				continue;
			}
			$hash_keys = [ 'core_file_hashes', 'loose_file_hashes' ];
			foreach ( $hash_keys as $hash_key ) {
				if ( empty( $details->$hash_key ) ) {
					continue;
				}
				foreach ( $details->$hash_key as $path => $file_hash ) {
					if ( $path !== $slug ) {
						continue;
					}
					if ( $hash && $file_hash !== $hash ) {
						continue;
					}
					$results[] = [
						'site_id'     => $site->site_id,
						'name'        => $site->name,
						'environment' => 'Production',
						'home_url'    => $site->home_url ?? '',
						'version'     => '',
						'hash'        => $file_hash,
						'status'      => '',
					];
				}
			}
			continue;
		}

		$columns = [];
		if ( $type === 'theme' ) {
			$columns = [ 'themes' ];
		} elseif ( $type === 'plugin' || $type === 'mu-plugin' ) {
			$columns = [ 'plugins' ];
		} else {
			$columns = [ 'plugins', 'themes' ];
		}

		foreach ( $columns as $column ) {
			$items = json_decode( $site->$column ?? '' );
			if ( ! is_array( $items ) ) {
				continue;
			}

			foreach ( $items as $item ) {
				if ( ( $item->name ?? '' ) !== $slug ) {
					continue;
				}

				// If hash provided, match by hash; otherwise match by slug alone
				if ( $hash && ( $item->hash ?? '' ) !== $hash ) {
					continue;
				}

				$results[] = [
					'site_id'     => $site->site_id,
					'name'        => $site->name,
					'environment' => 'Production',
					'home_url'    => $site->home_url ?? '',
					'version'     => $item->version ?? '',
					'hash'        => $item->hash ?? '',
					'status'      => $item->status ?? '',
				];
			}
		}
	}

	usort( $results, function ( $a, $b ) {
		return strcmp( $a['name'], $b['name'] );
	} );

	return $results;
}

/**
 * REST endpoint: Fleet site counts — slug|type → site_count map.
 *
 * Uses SecurityThreats::inventory() to get deduplicated component list,
 * then aggregates by slug|type for a quick lookup map.
 */
function captaincore_fleet_site_counts_func( WP_REST_Request $request ) {
	$inventory = CaptainCore\SecurityThreats::inventory();
	$counts    = [];

	foreach ( $inventory as $item ) {
		$key = $item['type'] . '|' . $item['slug'];
		if ( ! isset( $counts[ $key ] ) ) {
			$counts[ $key ] = 0;
		}
		$counts[ $key ] += $item['site_count'];
	}

	return $counts;
}

/**
 * Fleet severity counts — fleet-active components grouped by worst finding severity.
 *
 * Extracts all content hashes from active Production environments, matches them
 * against Security Finder components+findings, and returns unique component slugs
 * grouped by their worst severity level.
 *
 * @param bool $show_all  When true, include all findings; when false, respect elevated filter.
 * @return array|null      Null if SF tables don't exist.
 */
function captaincore_fleet_severity_counts_func( $show_all_or_request = false ) {
	$show_all = $show_all_or_request instanceof WP_REST_Request
		? ! empty( $show_all_or_request->get_param( 'show_all' ) )
		: (bool) $show_all_or_request;
	global $wpdb;

	$components_t = "{$wpdb->prefix}captaincore_sf_components";
	$findings_t   = "{$wpdb->prefix}captaincore_sf_findings";
	$env_table    = "{$wpdb->prefix}captaincore_environments";
	$sites_table  = "{$wpdb->prefix}captaincore_sites";

	// Gather all active production environments
	$environments = $wpdb->get_results( "
		SELECT e.plugins, e.themes
		FROM {$env_table} e
		JOIN {$sites_table} s ON e.site_id = s.site_id
		WHERE s.status = 'active'
		  AND s.provider IS NOT NULL
		  AND e.environment = 'Production'
		  AND e.plugins IS NOT NULL
	" );

	// Build hash → slug|type mapping and track fleet site counts per slug
	$hash_map    = []; // hash => ['slug' => ..., 'type' => ...]
	$fleet_sites = []; // slug|type => site_count

	foreach ( $environments as $env ) {
		$seen_in_env = []; // track slug|type per env to count sites correctly

		$plugins = json_decode( $env->plugins );
		if ( is_array( $plugins ) ) {
			foreach ( $plugins as $p ) {
				if ( $p->status !== 'active' ) continue;
				$hash = $p->hash ?? '';
				$slug = $p->name ?? '';
				if ( ! $hash || ! $slug ) continue;
				$hash_map[ $hash ] = [ 'slug' => $slug, 'type' => 'plugin' ];
				$key = "plugin|{$slug}";
				if ( ! isset( $seen_in_env[ $key ] ) ) {
					$fleet_sites[ $key ] = ( $fleet_sites[ $key ] ?? 0 ) + 1;
					$seen_in_env[ $key ] = true;
				}
			}
		}

		$themes = json_decode( $env->themes );
		if ( is_array( $themes ) ) {
			foreach ( $themes as $t ) {
				if ( $t->status !== 'active' ) continue;
				$hash = $t->hash ?? '';
				$slug = $t->name ?? '';
				if ( ! $hash || ! $slug ) continue;
				$hash_map[ $hash ] = [ 'slug' => $slug, 'type' => 'theme' ];
				$key = "theme|{$slug}";
				if ( ! isset( $seen_in_env[ $key ] ) ) {
					$fleet_sites[ $key ] = ( $fleet_sites[ $key ] ?? 0 ) + 1;
					$seen_in_env[ $key ] = true;
				}
			}
		}
	}

	$all_hashes = array_keys( $hash_map );
	if ( empty( $all_hashes ) ) {
		return [
			'counts'       => [ 'critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0 ],
			'by_severity'  => [ 'critical' => [], 'high' => [], 'medium' => [], 'low' => [] ],
			'fleet_hashes' => [],
		];
	}

	// Elevated filter
	$ef = $show_all ? '' : ' AND (f.elevated IS NULL OR f.elevated = 1)';

	// Batch query: worst severity per fleet hash
	$placeholders = implode( ',', array_fill( 0, count( $all_hashes ), '%s' ) );
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT c.content_hash, c.slug, c.component_type,
		        MAX(c.display_name) AS display_name,
		        MAX(CASE f.severity
		            WHEN 'critical' THEN 4
		            WHEN 'high' THEN 3
		            WHEN 'medium' THEN 2
		            WHEN 'low' THEN 1
		            ELSE 0
		        END) AS worst_sev_num,
		        COUNT(DISTINCT f.id) AS finding_count
		 FROM {$components_t} c
		 JOIN {$findings_t} f ON f.component_id = c.id{$ef}
		 WHERE c.content_hash IN ({$placeholders})
		 GROUP BY c.content_hash",
		...$all_hashes
	), ARRAY_A );

	// Deduplicate by slug|type — take worst severity across all fleet hashes
	$components = []; // slug|type => best data
	foreach ( $rows as $row ) {
		$key = $row['component_type'] . '|' . $row['slug'];
		if ( ! isset( $components[ $key ] ) || $row['worst_sev_num'] > $components[ $key ]['worst_sev_num'] ) {
			$components[ $key ] = [
				'slug'          => $row['slug'],
				'type'          => $row['component_type'],
				'display_name'  => $row['display_name'] ?: $row['slug'],
				'finding_count' => (int) $row['finding_count'],
				'worst_sev_num' => (int) $row['worst_sev_num'],
				'fleet_sites'   => $fleet_sites[ $key ] ?? 0,
			];
		} else {
			// Accumulate finding count from other hashes of same component
			$components[ $key ]['finding_count'] += (int) $row['finding_count'];
		}
	}

	// Group by worst severity
	$sev_labels = [ 4 => 'critical', 3 => 'high', 2 => 'medium', 1 => 'low' ];
	$by_severity = [ 'critical' => [], 'high' => [], 'medium' => [], 'low' => [] ];
	$counts      = [ 'critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0 ];

	foreach ( $components as $comp ) {
		$sev = $sev_labels[ $comp['worst_sev_num'] ] ?? null;
		if ( $sev ) {
			$by_severity[ $sev ][] = $comp;
			$counts[ $sev ]++;
		}
	}

	// Sort each severity bucket by fleet_sites descending
	foreach ( $by_severity as &$bucket ) {
		usort( $bucket, function( $a, $b ) {
			return $b['fleet_sites'] - $a['fleet_sites'];
		} );
	}
	unset( $bucket );

	return [
		'counts'       => $counts,
		'by_severity'  => $by_severity,
		'fleet_hashes' => array_flip( array_column( $rows, 'content_hash' ) ),
	];
}

/**
 * REST endpoint: Send malware alert email.
 */
function captaincore_malware_alert_func( WP_REST_Request $request ) {
	$site_name   = sanitize_text_field( $request->get_param( 'site_name' ) );
	$environment = sanitize_text_field( $request->get_param( 'environment' ) ?: 'Production' );
	$home_url    = esc_url_raw( $request->get_param( 'home_url' ) ?: '' );
	$domain      = sanitize_text_field( $request->get_param( 'domain' ) ?: '' );
	$findings    = $request->get_param( 'findings' );

	if ( empty( $findings ) || ! is_array( $findings ) ) {
		return new WP_Error( 'missing_findings', 'At least one finding is required.', [ 'status' => 400 ] );
	}

	// Sanitize findings
	$sanitized_findings = [];
	foreach ( $findings as $f ) {
		$sanitized_findings[] = (object) [
			'filename'              => sanitize_text_field( $f['filename'] ?? '' ),
			'signature_name'        => sanitize_text_field( $f['signature_name'] ?? 'Malware' ),
			'signature_description' => sanitize_text_field( $f['signature_description'] ?? '' ),
		];
	}

	if ( ! CaptainCore\MalwareFindings::security_emails_enabled() ) {
		return [
			'success' => true,
			'message' => "Security alert emails are off; nothing sent for {$site_name}. Record findings through the CLI's malware-alert ingest instead.",
			'domain'  => $domain,
		];
	}

	CaptainCore\Mailer::send_malware_alert( $site_name, $environment, $home_url, $sanitized_findings );

	return [
		'success' => true,
		'message' => "Malware alert sent for {$site_name}",
		'domain'  => $domain,
	];
}

/**
 * REST endpoint: Register or update a security patch.
 */
function captaincore_security_patches_register_func( WP_REST_Request $request ) {
	$data = [
		'slug'            => sanitize_text_field( $request->get_param( 'slug' ) ),
		'version'         => sanitize_text_field( $request->get_param( 'version' ) ),
		'type'            => sanitize_text_field( $request->get_param( 'type' ) ?: 'plugin' ),
		'title'           => sanitize_text_field( $request->get_param( 'title' ) ),
		'patched_version' => sanitize_text_field( $request->get_param( 'patched_version' ) ),
		'download_url'    => esc_url_raw( $request->get_param( 'download_url' ) ),
		'description'     => sanitize_textarea_field( $request->get_param( 'description' ) ?? '' ),
		'severity'        => sanitize_text_field( $request->get_param( 'severity' ) ?? '' ),
	];

	if ( empty( $data['slug'] ) || empty( $data['version'] ) || empty( $data['patched_version'] ) || empty( $data['download_url'] ) ) {
		return new WP_Error( 'missing_fields', 'slug, version, patched_version, and download_url are required.', [ 'status' => 400 ] );
	}

	return CaptainCore\SecurityPatches::register( $data );
}

/**
 * REST endpoint: List all registered security patches.
 */
function captaincore_security_patches_list_func( WP_REST_Request $request ) {
	return CaptainCore\SecurityPatches::all();
}

/**
 * REST endpoint: Delete a security patch by ID.
 */
function captaincore_security_patches_delete_func( WP_REST_Request $request ) {
	$id = absint( $request->get_param( 'id' ) );
	CaptainCore\SecurityPatches::remove( $id );
	return [ 'deleted' => true, 'id' => $id ];
}

/**
 * REST endpoint: Check components for available security patches (public).
 */
function captaincore_security_patches_check_func( WP_REST_Request $request ) {
	$body = $request->get_json_params();
	$components = $body['components'] ?? [];

	if ( empty( $components ) || ! is_array( $components ) ) {
		return new WP_Error( 'missing_components', 'A components array is required.', [ 'status' => 400 ] );
	}

	return CaptainCore\SecurityPatches::check( $components );
}

/**
 * REST endpoint: Full patch manifest for the Cloudflare Worker to cache.
 * Returns patches keyed by plugin file path for WordPress update API compatibility.
 */
function captaincore_security_patches_manifest_func( WP_REST_Request $request ) {
	$patches  = CaptainCore\SecurityPatches::all();
	$manifest = [
		'patches'    => [],
		'generated'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
	];

	foreach ( $patches as $patch ) {
		$key = "{$patch->type}|{$patch->slug}|{$patch->version}";
		$manifest['patches'][ $key ] = [
			'slug'            => $patch->slug,
			'version'         => $patch->version,
			'type'            => $patch->type,
			'title'           => $patch->title,
			'patched_version' => $patch->patched_version,
			'download_url'    => $patch->download_url,
			'description'     => $patch->description,
			'severity'        => $patch->severity,
		];
	}

	return $manifest;
}

/**
 * REST endpoint: Email subscription management (subscribe/unsubscribe)
 * Returns HTML response data that will be served by the pre_serve filter
 */
function captaincore_email_subscription_func( WP_REST_Request $request ) {
	$user_id = absint( $request->get_param( 'id' ) );
	$email   = sanitize_email( $request->get_param( 'email' ) );
	$token   = sanitize_text_field( $request->get_param( 'token' ) );
	$action  = sanitize_text_field( $request->get_param( 'action' ) );

	if ( ! $user_id || ! $email || ! $token || ! $action ) {
		return [ 'html' => captaincore_email_subscription_page( 'Invalid email subscription link.', 'Manage subscription' ) ];
	}

	$user = get_user_by( 'ID', $user_id );
	if ( ! $user || $user->user_email !== $email ) {
		return [ 'html' => captaincore_email_subscription_page( 'Invalid email subscription token.', 'Manage subscription' ) ];
	}

	$user_token = wp_hash( $user->user_registered );
	if ( $token !== $user_token ) {
		return [ 'html' => captaincore_email_subscription_page( 'Invalid email subscription token.', 'Manage subscription' ) ];
	}

	$user_email  = $user->user_email;
	$base_url    = rest_url( 'captaincore/v1/email/subscription' );

	if ( $action === 'subscribe' ) {
		$user->add_role( 'email_subscriber' );
		$unsubscribe_url = add_query_arg( [
			'id'     => $user_id,
			'email'  => $user_email,
			'token'  => $user_token,
			'action' => 'unsubscribe'
		], $base_url );
		$html = "Your email <strong>{$email}</strong> has been subscribed.<br>
			<small>Click here to <a href='{$unsubscribe_url}'>unsubscribe</a></small>";
		return [ 'html' => captaincore_email_subscription_page( $html, 'Subscribe to email newsletters' ) ];
	}

	if ( $action === 'unsubscribe' ) {
		$user->remove_role( 'email_subscriber' );
		$subscribe_url = add_query_arg( [
			'id'     => $user_id,
			'email'  => $user_email,
			'token'  => $user_token,
			'action' => 'subscribe'
		], $base_url );
		$html = "Your email <strong>{$email}</strong> has been unsubscribed.<br>
			<small>Click here to <a href='{$subscribe_url}'>resubscribe</a></small>";
		return [ 'html' => captaincore_email_subscription_page( $html, 'Unsubscribe from email newsletters' ) ];
	}

	return [ 'html' => captaincore_email_subscription_page( 'Invalid action.', 'Manage subscription' ) ];
}

/**
 * Serve HTML response for email subscription endpoint instead of JSON
 */
function captaincore_email_subscription_serve_html( $served, $result, $request, $server ) {
	if ( $request->get_route() !== '/captaincore/v1/email/subscription' ) {
		return $served;
	}

	$data = $result->get_data();
	if ( ! isset( $data['html'] ) ) {
		return $served;
	}

	header( 'Content-Type: text/html; charset=UTF-8' );
	echo $data['html'];
	return true;
}
add_filter( 'rest_pre_serve_request', 'captaincore_email_subscription_serve_html', 10, 4 );

/**
 * Generate a simple HTML page for email subscription responses
 */
function captaincore_email_subscription_page( $message, $title ) {
	$site_name = get_bloginfo( 'name' );
	return "<!DOCTYPE html>
<html>
<head>
	<meta charset='UTF-8'>
	<meta name='viewport' content='width=device-width, initial-scale=1.0'>
	<title>{$title} - {$site_name}</title>
	<style>
		body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, sans-serif; background: #f5f5f5; margin: 0; padding: 40px 20px; }
		.container { max-width: 500px; margin: 0 auto; background: white; padding: 40px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); text-align: center; }
		h1 { font-size: 24px; color: #333; margin: 0 0 20px; }
		p { color: #666; line-height: 1.6; }
		a { color: #0073aa; }
		small { color: #999; }
	</style>
</head>
<body>
	<div class='container'>
		<h1>{$title}</h1>
		<p>{$message}</p>
	</div>
</body>
</html>";
}

/**
 * Failure counters for the unauthenticated login endpoint.
 *
 * /login is reachable without a session and answers with a different string for
 * a wrong password, a wrong one-time code and an unknown account, so without a
 * counter it is a credential oracle that can be queried as fast as the host
 * replies. Keyed on both the client address and the submitted login so neither
 * a single address nor a single account can be ground down.
 *
 * @param string $login Submitted user login.
 * @return array Transient keys to check and increment.
 */
function captaincore_login_throttle_keys( $login, $scope = 'login' ) {
	$ip     = CaptainCore\GeoIP::client_ip();
	$prefix = $scope === 'reset' ? 'cc_reset' : 'cc_login';
	return [
		"{$prefix}_ip_" . md5( (string) $ip ),
		"{$prefix}_user_" . md5( strtolower( (string) $login ) ),
	];
}

function captaincore_login_is_throttled( $keys, $limit = 10 ) {
	foreach ( $keys as $key ) {
		if ( (int) get_transient( $key ) >= $limit ) {
			return true;
		}
	}
	return false;
}

function captaincore_login_record_failure( $keys, $window = 900 ) {
	foreach ( $keys as $key ) {
		set_transient( $key, (int) get_transient( $key ) + 1, $window );
	}
}

function captaincore_login_clear_failures( $keys ) {
	foreach ( $keys as $key ) {
		delete_transient( $key );
	}
}

/**
 * Whether this sign-in has to be verified by email before it may complete.
 *
 * Shared by the CaptainCore secure login endpoint and the wp-login.php /
 * XML-RPC guard so both entry points reach the same decision. A user with TOTP
 * is already covered by their second factor. When GeoIP cannot resolve (missing
 * database, private range, odd headers) the login proceeds without adding to
 * trust - hard-failing there would lock people out on a stale database.
 *
 * Sends the verification email as a side effect when it returns true.
 *
 * @param WP_User $user Authenticated user.
 * @return bool True when a verification email was sent and the sign-in must halt.
 */
function captaincore_login_requires_verification( $user ) {
	if ( ! ( $user instanceof WP_User ) ) {
		return false;
	}
	if ( (bool) get_user_meta( $user->ID, 'captaincore_2fa_enabled', true ) ) {
		return false;
	}

	$fingerprint = CaptainCore\GeoIP::fingerprint( CaptainCore\GeoIP::client_ip() );
	if ( $fingerprint === null || ! empty( $fingerprint['is_local'] ) || empty( $fingerprint['lookup_ok'] ) ) {
		return false;
	}

	if ( CaptainCore\TrustedLogins::is_trusted( $user->ID, $fingerprint ) ) {
		CaptainCore\TrustedLogins::touch( $user->ID, $fingerprint );
		return false;
	}

	$token      = CaptainCore\PendingVerification::create( $user->ID, $fingerprint );
	$verify_url = CaptainCore\PendingVerification::verify_url( $user->ID, $token );
	CaptainCore\Mailer::send_login_verification( $user, $verify_url, $fingerprint );
	return true;
}

/**
 * Whether a CaptainCore login guard should stay out of the way for this request.
 *
 * @param mixed $user Whatever the authenticate filter currently holds.
 * @return bool
 */
function captaincore_login_guard_should_skip( $user ) {
	// Leave WP-CLI alone.
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		return true;
	}
	// The CaptainCore secure login endpoint runs these checks itself.
	if ( ! empty( $GLOBALS['captaincore_login_in_progress'] ) ) {
		return true;
	}
	// Application passwords are for integrations and never carry a second
	// factor by design; they authenticate at priority 20, so by the time this
	// runs the action has already fired.
	if ( did_action( 'application_password_did_authenticate' ) ) {
		return true;
	}
	return false;
}

/**
 * Apply the login throttle to wp-login.php and XML-RPC.
 *
 * Runs ahead of core's username/password check so a throttled login never
 * reaches the password comparison. The secure login endpoint keeps its own
 * matching calls; without this the throttle only covered one of three ways in.
 */
function captaincore_throttle_wp_login( $user, $username = '' ) {
	if ( captaincore_login_guard_should_skip( $user ) || $username === '' ) {
		return $user;
	}
	if ( captaincore_login_is_throttled( captaincore_login_throttle_keys( $username ) ) ) {
		return new WP_Error( 'captaincore_throttled', '<strong>Error:</strong> Too many attempts. Please try again later.' );
	}
	return $user;
}
add_filter( 'authenticate', 'captaincore_throttle_wp_login', 5, 2 );

function captaincore_record_wp_login_failure( $username ) {
	captaincore_login_record_failure( captaincore_login_throttle_keys( $username ) );
}
add_action( 'wp_login_failed', 'captaincore_record_wp_login_failure' );

function captaincore_clear_wp_login_failures( $user_login ) {
	captaincore_login_clear_failures( captaincore_login_throttle_keys( $user_login ) );
}
add_action( 'wp_login', 'captaincore_clear_wp_login_failures' );

/**
 * Require a trusted location on wp-login.php and XML-RPC.
 *
 * Hooked at priority 30 - AFTER core's username/password check at 20 - because
 * this sends an email. wp_authenticate_user (where the 2FA guard lives) runs
 * BEFORE the password is verified, so challenging there would let anyone
 * trigger verification mail for any username they can name.
 */
function captaincore_enforce_login_location( $user ) {
	if ( captaincore_login_guard_should_skip( $user ) || ! ( $user instanceof WP_User ) ) {
		return $user;
	}
	if ( ! captaincore_login_requires_verification( $user ) ) {
		return $user;
	}
	return new WP_Error(
		'captaincore_verification_required',
		'<strong>Check your email.</strong> This sign-in came from a new location, so we sent a link to finish signing in.'
	);
}
add_filter( 'authenticate', 'captaincore_enforce_login_location', 30 );

function captaincore_login_func( WP_REST_Request $request ) {

	// Mark that authentication is happening inside the CaptainCore secure login
	// flow. This endpoint enforces 2FA itself (TOTP check below), so the
	// `wp_authenticate_user` guard that blocks 2FA users on standard wp-login.php
	// must let the wp_authenticate()/wp_signon() calls here pass through.
	$GLOBALS['captaincore_login_in_progress'] = true;

	$post = json_decode( file_get_contents( 'php://input' ) );

	// A non-string command (a JSON `true`) type-juggles past every loose
	// comparison in the ladder below at once - true == "reset" is true for any
	// non-empty string - so a single request would fall into whichever branch
	// returned first. The /api endpoint already guards this; match it here.
	if ( ! is_object( $post ) || ! isset( $post->command ) || ! is_string( $post->command ) ) {
		return new WP_Error( 'invalid_command', 'Invalid request.', [ 'status' => 400 ] );
	}

	if ( $post->command === "reset" ) {

		// Answer identically whether or not the account exists. Returning null
		// for an unknown login and true for a known one made this an account
		// oracle, and the interface renders the same copy either way. The
		// throttle also stops it being used to send unlimited reset mail.
		$response = [ "message" => "If that account exists, a reset link is on its way." ];

		// Reset counts against its own keys. Sharing the sign-in counter meant
		// ten anonymous reset requests locked the named account out of signing
		// in for the throttle window, password and TOTP notwithstanding.
		$throttle_keys = captaincore_login_throttle_keys( $post->login->user_login, 'reset' );
		if ( captaincore_login_is_throttled( $throttle_keys ) ) {
			return $response;
		}
		captaincore_login_record_failure( $throttle_keys );

		$user_data = get_user_by( 'login', $post->login->user_login );
		if ( ! $user_data ) {
			$user_data = get_user_by( 'email', $post->login->user_login );
		}
		if ( ! $user_data ) {
			return $response;
		}

		// Generate the key
		$key = get_password_reset_key( $user_data );

		if ( ! is_wp_error( $key ) ) {
			// Use the Custom CaptainCore Mailer
			CaptainCore\Mailer::send_password_reset( $user_data, $key );
		}

		return $response;
	}

	if ( $post->command === "signIn" ) {
		$credentials = [
			"user_login"    => $post->login->user_login,
			"user_password" => $post->login->user_password,
			"remember"      => true,
		];

		$throttle_keys = captaincore_login_throttle_keys( $post->login->user_login );
		if ( captaincore_login_is_throttled( $throttle_keys ) ) {
			return [ "errors" => "Too many attempts. Try again later." ];
		}

		$current_user = wp_authenticate( $post->login->user_login, $post->login->user_password );

		if ( is_wp_error( $current_user ) ) {
			captaincore_login_record_failure( $throttle_keys );
			return [ "errors" => "Login failed." ];
		}

		$tfa_enabled = (bool) get_user_meta( $current_user->ID, 'captaincore_2fa_enabled', true );
		if ( $tfa_enabled && empty( $post->login->tfa_code ) ) {
			return [ "info" =>  "Enter one time password." ];
		}
		if ( $tfa_enabled ) {
			$tfa_enabled_check = ( new CaptainCore\User( $current_user->ID, true ) )->tfa_login( $post->login->tfa_code );
			if ( ! $tfa_enabled_check ) {
				captaincore_login_record_failure( $throttle_keys );
				return [ "errors" =>  "One time password is invalid." ];
			}
		}

		// Credentials and any second factor are good from here on.
		captaincore_login_clear_failures( $throttle_keys );

		// When 2FA is not enabled, require that the login originate from a trusted
		// location. An unknown location triggers an email-verify step and halts
		// the sign-in until the user clicks the emailed link.
		if ( captaincore_login_requires_verification( $current_user ) ) {
			return [ "info" => "We sent a verification email to finish signing in." ];
		}

		if ( function_exists( "wpgraphql_cors_signon" ) ) {
			wpgraphql_cors_signon( $credentials, true );
		} else {
			wp_signon( $credentials );
		}
		return [ "message" =>  "Logged in." ];
	}

	if ( $post->command === "signOut" ) {
		// REST + cookie without a nonce: determine_current_user resolves to 0
		// as CSRF protection, so wp_logout()'s internal session destroy is a
		// no-op and leaves the row in session_tokens usermeta. Parse the
		// cookie directly to kill the exact session before calling wp_logout.
		if ( function_exists( 'wp_parse_auth_cookie' ) ) {
			$cookie = wp_parse_auth_cookie( '', 'logged_in' );
			if ( is_array( $cookie ) && ! empty( $cookie['username'] ) && ! empty( $cookie['token'] ) ) {
				$cookie_user = get_user_by( 'login', $cookie['username'] );
				if ( $cookie_user ) {
					WP_Session_Tokens::get_instance( $cookie_user->ID )->destroy( $cookie['token'] );
				}
			}
		}
		wp_logout();
	}

	if ( $post->command === "createAccount" ) {

		$errors   = [];
		$password = $post->login->password;
		$invites  = new CaptainCore\Invites();
		$results  = $invites->where( [
			"account_id" => $post->invite->account,
			"token"      => $post->invite->token,
		 ] );
		if ( count( $results ) == "1" && captaincore_invite_is_valid( $results[0] ) ) {
			$record = $results[0];

			if (strlen($password) < 8) {
				$errors[] = "Password too short!";
			}
		
			if (!preg_match("#[0-9]+#", $password)) {
				$errors[] = "Password must include at least one number!";
			}
		
			if (!preg_match("#[a-zA-Z]+#", $password)) {
				$errors[] = "Password must include at least one letter!";
			}     
		
			if ( count($errors) > 0 ) {
				return [ "errors" => $errors ];
			}

			// Add account ID to current user
			$userdata = array(
				'user_login' => $record->email,
				'user_email' => $record->email,
				'user_pass'  => $password,
			);
			
			// Generate new user
			$user_id = wp_insert_user( $userdata );

			if ( is_wp_error( $user_id ) ) {
				return [ "error" => "Account already taken or invalid invite." ];
			}

			// Assign permission to account at the tier the invite was issued for.
			// assign_accounts() defaults to full, so without this an invitee sent
			// a restricted invite arrived with full access to the whole account.
			( new CaptainCore\User( $user_id, true ) )->assign_accounts(
				[ $record->account_id ],
				empty( $record->level ) ? 'full' : $record->level
			);

			$account = new CaptainCore\Account( $record->account_id, true );
			$account->calculate_totals();

			$invite = new CaptainCore\Invite( $record->invite_id );
			$invite->mark_accepted();

			// Sign into new account
			$credentials = [
				"user_login"    => $record->email,
				"user_password" => $password,
				"remember"      => true,
			];

			$current_user = wp_signon( $credentials );

			// Clicking the invite link proves email possession, so the current
			// location is trusted without a second email round-trip.
			if ( $user_id ) {
				$fingerprint = CaptainCore\GeoIP::fingerprint( CaptainCore\GeoIP::client_ip() );
				if ( $fingerprint !== null ) {
					CaptainCore\TrustedLogins::add( (int) $user_id, $fingerprint, 'invite' );
				}
			}

			return [ "message" => "New account created." ];
		}
		return  [ "error" => "Account already taken or invalid invite." ];
	}

}

/**
 * Email-link handler for new-location sign-in verification.
 *
 * Invoked by the link in the Mailer::send_login_verification email. Validates
 * the single-use token, persists the fingerprint as trusted, and issues a
 * standard WP auth cookie before redirecting to /account/.
 */
function captaincore_verify_login_func( WP_REST_Request $request ) {
	$user_id   = (int) $request->get_param( 'user' );
	$token     = (string) $request->get_param( 'token' );
	$login_url = home_url( '/account/login' );
	$home_url  = home_url( '/account/' );

	if ( $user_id <= 0 || $token === '' ) {
		wp_redirect( add_query_arg( 'verify', 'invalid', $login_url ) );
		exit;
	}

	$user = get_user_by( 'id', $user_id );
	if ( ! $user ) {
		wp_redirect( add_query_arg( 'verify', 'invalid', $login_url ) );
		exit;
	}

	$fingerprint = CaptainCore\PendingVerification::consume( $user_id, $token );
	if ( $fingerprint === null ) {
		wp_redirect( add_query_arg( 'verify', 'expired', $login_url ) );
		exit;
	}

	// Trust this location for future logins.
	CaptainCore\TrustedLogins::add( $user_id, $fingerprint, 'email_verify' );

	// Issue a standard WP auth cookie without re-entering a password — the
	// email click is the second factor here.
	wp_set_current_user( $user_id );
	wp_set_auth_cookie( $user_id, true );

	wp_redirect( $home_url );
	exit;
}

/**
 * GET /captaincore/v1/sessions — active sessions for the current user.
 */
function captaincore_sessions_list_func( WP_REST_Request $request ) {
	return [ 'sessions' => CaptainCore\Sessions::list_for_user( get_current_user_id() ) ];
}

/**
 * DELETE /captaincore/v1/sessions — kill a specific session by hash, or all
 * sessions other than the current one when `all_others=1` is passed.
 * Never destroys the current session — use sign-out for that.
 */
function captaincore_sessions_destroy_func( WP_REST_Request $request ) {
	$user_id = get_current_user_id();
	$params  = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		$params = [];
	}

	if ( ! empty( $params['all_others'] ) ) {
		$count = CaptainCore\Sessions::destroy_others( $user_id );
		return [ 'destroyed' => (int) $count, 'sessions' => CaptainCore\Sessions::list_for_user( $user_id ) ];
	}

	$hash = isset( $params['hash'] ) ? (string) $params['hash'] : '';
	if ( $hash === '' || ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
		return new WP_Error( 'invalid_hash', 'Valid session hash required.', [ 'status' => 400 ] );
	}

	$ok = CaptainCore\Sessions::destroy_by_hash( $user_id, $hash );
	if ( ! $ok ) {
		return new WP_Error( 'not_destroyed', 'Session could not be destroyed (not found or is current).', [ 'status' => 400 ] );
	}
	return [ 'destroyed' => 1, 'sessions' => CaptainCore\Sessions::list_for_user( $user_id ) ];
}

/**
 * Auto-trust the current request's fingerprint after a WP password reset.
 *
 * Clicking the "reset your password" email link proves mailbox possession, so
 * we treat the location where the reset completes as trusted — otherwise the
 * user would have to email-verify again the next time they sign in.
 */
add_action( 'password_reset', function ( $user, $new_pass ) {
	if ( ! $user || ! isset( $user->ID ) ) {
		return;
	}
	$fingerprint = CaptainCore\GeoIP::fingerprint( CaptainCore\GeoIP::client_ip() );
	if ( $fingerprint === null ) {
		return;
	}
	CaptainCore\TrustedLogins::add( (int) $user->ID, $fingerprint, 'password_reset' );
	CaptainCore\PendingVerification::clear( (int) $user->ID );
}, 10, 2 );

function human_filesize( $bytes, $decimals = 2 ) {
	$size   = [ 'B', 'kB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB' ];
	$factor = floor( ( strlen( $bytes ) - 1 ) / 3 );
	return sprintf( "%.{$decimals}f", $bytes / pow( 1024, $factor ) ) . @$size[ $factor ];
}

// Checks current user for valid permissions
function captaincore_verify_permissions( $site_id ) {
	return ( new CaptainCore\Sites )->verify( $site_id );
}

// Checks current user for valid permissions
function captaincore_verify_permissions_account( $account_id ) {
	return ( new CaptainCore\User )->verify_accounts( [ $account_id ] );
}


function captaincore_run_background_command( $command ) {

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
	$response = wp_remote_post( captaincore_cli_address() . "/run/background", $data );
	if ( is_wp_error( $response ) ) {
		$error_message = $response->get_error_message();
		return "Something went wrong: $error_message";
	}

	return $response["body"];
}

function captaincore_download_snapshot_email( $snapshot_id ) {

	// Fetch snapshot details
	$snapshot = ( new CaptainCore\Snapshots )->get( $snapshot_id );
	$domain   = ( new CaptainCore\Sites )->get( $snapshot->site_id )->name;

	// Generate download url to snapshot
	$home_url     = home_url();
	$file_name    = substr($snapshot->snapshot_name, 0, -4);
	$download_url = "{$home_url}/wp-json/captaincore/v1/site/{$snapshot->site_id}/snapshots/{$snapshot->snapshot_id}-{$snapshot->token}/{$file_name}";

    // Use Mailer
    \CaptainCore\Mailer::send_snapshot_ready( $snapshot->email, $domain, $snapshot_id, $download_url );
}

function captaincore_snapshot_download_link( $snapshot_id ) {
	$command = "snapshot fetch-link $snapshot_id";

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
		'body'        => json_encode( [ "command" => $command ] ), 
		'method'      => 'POST', 
		'data_format' => 'body' 
	];

	// Add command to dispatch server
	$response = wp_remote_post( captaincore_cli_address() . "/run", $data );

	return $response["body"];
}

// allow SVGs
function cc_mime_types( $mimes ) {
	$mimes['svg'] = 'image/svg+xml';
	return $mimes;
}
add_filter( 'upload_mimes', 'cc_mime_types' );

// Custom payment link for speedy checkout
function captaincore_get_checkout_payment_url( $payment_url ) {

	// Current $payment_url is
	// https://captcore-sitename.com/checkout/order-pay/1918?pay_for_order=true&key=wc_order_576c79296c346&subscription_renewal=true
	// Replace with
	// https://captcore-sitename.com/checkout-express/1918/?pay_for_order=true&key=wc_order_576c79296c346&subscription_renewal=true
	$home_url        = esc_url( home_url( '/' ) );
	$new_payment_url = str_replace( $home_url . 'checkout/order-pay/', $home_url . 'checkout-express/', $payment_url );

	return $new_payment_url;
}

// Checks subscription for additional emails
add_filter( 'woocommerce_email_recipient_customer_completed_order', 'woocommerce_email_customer_invoice_add_recipients', 10, 2 );
add_filter( 'woocommerce_email_recipient_customer_completed_renewal_order', 'woocommerce_email_customer_invoice_add_recipients', 10, 2 );
add_filter( 'woocommerce_email_recipient_customer_renewal_invoice', 'woocommerce_email_customer_invoice_add_recipients', 10, 2 );
add_filter( 'woocommerce_email_recipient_customer_invoice', 'woocommerce_email_customer_invoice_add_recipients', 10, 2 );

function woocommerce_email_customer_invoice_add_recipients( $recipient, $order ) {

	// Finds CaptainCore account
	$account_id = $order->get_meta( 'captaincore_account_id' );
	$account    = ( new CaptainCore\Accounts )->get( $account_id );
	if ( $account ) {
		$plan   = json_decode( $account->plan );
		if ( ! empty( $plan->additional_emails ) ) {
			$recipient .= ", {$plan->additional_emails}";
		}
	}

	return $recipient;
}
function my_acf_input_admin_footer() {
?>
<script type="text/javascript">
	acf.add_action('ready', function( $el ){

	// $el will be equivalent to $('body')

	// find a specific field
	staging_address = jQuery('#acf-field_57b7a2532cc5f');

	if(staging_address) {

		function sync_button() {
			// Copy production address to staging field
			jQuery('#acf-field_57b7a25d2cc60').val(jQuery('#acf-field_5619c94518f1c').val());

			// Copy production username to staging field
			if (jQuery('#acf-field_5619c94518f1c').val().includes(".kinsta.") ) {
				jQuery('#acf-field_57b7a2642cc61').val(jQuery('#acf-field_5619c97c18f1d').val() );
			} else {
				jQuery('#acf-field_57b7a2642cc61').val(jQuery('#acf-field_5619c97c18f1d').val() + "-staging");
			}

			// Copy production password to staging field (If Kinsta address)
			if (jQuery('#acf-field_5619c94518f1c').val().includes(".kinsta.") ) {
				jQuery('#acf-field_57b7a26b2cc62').val(jQuery('#acf-field_5619c98218f1e').val());
			}

			// Copy production protocol to staging field
			jQuery('#acf-field_57b7a2712cc63').val(jQuery('#acf-field_5619c98918f1f').val());

			// Copy production port to staging field
			jQuery('#acf-field_57b7a2772cc64').val(jQuery('#acf-field_5619c99d18f20').val());

			// Copy production database info to staging fields
			jQuery('#acf-field_5a90ba0c6c61a').val(jQuery('#acf-field_5a69f0a6e9686').val());
			jQuery('#acf-field_5a90ba1e6c61b').val(jQuery('#acf-field_5a69f0cce9687').val());

			// Copy production home directory to staging field
			jQuery('#acf-field_5845da68fc2c9').val(jQuery('#acf-field_58422bd538c32').val());
		}

		jQuery('.acf-field.acf-field-text.acf-field-57b7a25d2cc60').before('<div class="sync-button acf-field acf-field-text"><a href="#">Preload from Production</a></div>');
		jQuery('.sync-button a').click(function(e) {
			sync_button();
			return false;
		});
	}

	// do something to $field

});
</script>
<style>
.acf-postbox.seamless > .acf-fields > .acf-field.sync-button {
	position: absolute;
	right: 10px;
	padding-top: 10px;
	z-index: 9999;
}

</style>
<?php

}

add_action( 'acf/input/admin_footer', 'my_acf_input_admin_footer' );

add_filter(
	'query_vars', function( $vars ) {
		$vars[] = 'tag__in';
		$vars[] = 'tag__not_in';
		return $vars;
	}
);

// Custom filesize function
function captaincore_human_filesize( $size, $precision = 2 ) {
	$units = [ 'B', 'kB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB' ];
	$step  = 1024;
	$i     = 0;
	while ( ( $size / $step ) > 0.9 ) {
		$size = $size / $step;
		$i++;
	}
	return round( $size, $precision ) . $units[ $i ];
}

// Adds ACF Option page
if( function_exists('acf_add_options_page') ) {
	acf_add_options_page();
}

function sort_by_name($a, $b) {
    return strcmp($a["name"], $b["name"]);
}

function captaincore_fetch_socket_address() {
	$captaincore_cli_address = captaincore_cli_address();
	$socket_address          = str_replace( [ "https://", "http://" ], [ "wss://", "ws://" ], $captaincore_cli_address );
	if ( defined( 'CAPTAINCORE_CLI_SOCKET_ADDRESS' ) ) {
		$socket_address = "wss://" . CAPTAINCORE_CLI_SOCKET_ADDRESS;
	}
	return $socket_address;
}

/* -------------------------------------------------------------------------
 *  ENFORCE 2FA ON STANDARD WP LOGIN
 * ------------------------------------------------------------------------- */

add_filter( 'wp_authenticate_user', 'captaincore_enforce_2fa_on_wp_login', 10, 2 );

/**
 * Block password-only logins for users who enabled two-factor in CaptainCore.
 *
 * 2FA is only collected on the CaptainCore secure login page. The native
 * wp-login.php form (and XML-RPC) have no field for the one-time password, so
 * a 2FA user could otherwise sign in there with just a username and password —
 * bypassing their second factor. This guard fires on username/password auth
 * (not application passwords or cookies), so API integrations keep working.
 *
 * @param WP_User|WP_Error $user     Authenticated user, or error from an earlier filter.
 * @param string           $password Plaintext password submitted (unused).
 * @return WP_User|WP_Error
 */
function captaincore_enforce_2fa_on_wp_login( $user, $password ) {

	// Leave WP-CLI alone.
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		return $user;
	}

	// The CaptainCore secure login endpoint enforces TOTP itself — let it through.
	if ( ! empty( $GLOBALS['captaincore_login_in_progress'] ) ) {
		return $user;
	}

	// Only act once credentials have resolved to a real user.
	if ( ! ( $user instanceof WP_User ) ) {
		return $user;
	}

	$tfa_enabled = (bool) get_user_meta( $user->ID, 'captaincore_2fa_enabled', true );
	if ( ! $tfa_enabled ) {
		return $user;
	}

	// Point the user at the secure login page that can collect their one-time password.
	$configurations = \CaptainCore\Configurations::get();
	$path           = isset( $configurations->path ) ? $configurations->path : '/account/';
	$login_url      = home_url( untrailingslashit( $path ) . '/login' );

	return new WP_Error(
		'captaincore_2fa_required',
		sprintf(
			'<strong>Error:</strong> Two-factor authentication is required for this account. Please sign in through the <a href="%s">secure login page</a>.',
			esc_url( $login_url )
		)
	);
}

/* -------------------------------------------------------------------------
 *  CUSTOM LOGIN URL REDIRECT
 * ------------------------------------------------------------------------- */

add_filter( 'login_url', 'captaincore_override_login_url', 10, 3 );

/**
 * True when the site uses pretty permalinks. The /account app is reached through
 * rewrite rules (CaptainCore\Router), which Plain permalinks never consult, so on
 * Plain every app URL, /account/login included, renders the home page instead.
 */
function captaincore_has_pretty_permalinks() {
    return (string) get_option( 'permalink_structure' ) !== '';
}

function captaincore_override_login_url( $login_url, $redirect, $force_reauth ) {
    
    // Do not override URL if generating via WP-CLI.
    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        return $login_url;
    }

    // On Plain permalinks the custom login page cannot load, so keep
    // wp-login.php until a structure is chosen (the admin notice below asks).
    if ( ! captaincore_has_pretty_permalinks() ) {
        return $login_url;
    }

    // 1. Get the CaptainCore mount path (e.g., "/account/")
    $configurations = \CaptainCore\Configurations::get();
    $path           = isset( $configurations->path ) ? $configurations->path : '/account/';
    
    // 2. Build the new login URL (e.g., https://anchor.localhost/account/login)
    // The Vue router defined in templates/core.php handles the '/login' endpoint
    $custom_login_url = home_url( untrailingslashit( $path ) . '/login' );

    // 3. Preserve redirect parameters if they exist
    if ( ! empty( $redirect ) ) {
        $custom_login_url = add_query_arg( 'redirect_to', urlencode( $redirect ), $custom_login_url );
    }

    return $custom_login_url;
}

add_action( 'admin_notices', 'captaincore_permalinks_notice' );

function captaincore_permalinks_notice() {
    if ( captaincore_has_pretty_permalinks() || ! current_user_can( 'manage_options' ) ) {
        return;
    }
    printf(
        '<div class="notice notice-error"><p><strong>CaptainCore Manager needs pretty permalinks.</strong> Its dashboard and login page only load with a permalink structure other than Plain. <a href="%s">Choose one under Settings &rarr; Permalinks</a>.</p></div>',
        esc_url( admin_url( 'options-permalink.php' ) )
    );
}

/* -------------------------------------------------------------------------
 *  REDIRECTS FOR LOGGED IN USERS
 * ------------------------------------------------------------------------- */

// Intercept access to WooCommerce "My Account" page
add_action( 'template_redirect', 'captaincore_redirect_woo_to_app' );

function captaincore_redirect_woo_to_app() {
    // Check if on WooCommerce Account page and user is logged in
    if ( function_exists( 'is_account_page' ) && is_account_page() && is_user_logged_in() ) {
        
        $configurations = \CaptainCore\Configurations::get();
        $path           = isset( $configurations->path ) ? $configurations->path : '/account/';

        wp_redirect( home_url( $path ) );
        exit;
    }
}

/* -------------------------------------------------------------------------
 *  OVERRIDE DEFAULT WP PASSWORD RESET EMAIL
 * ------------------------------------------------------------------------- */

add_filter( 'retrieve_password_message', 'captaincore_custom_password_reset_email', 10, 4 );

function captaincore_custom_password_reset_email( $message, $key, $user_login, $user_data ) {
    
    // Trigger our custom HTML email
    CaptainCore\Mailer::send_password_reset( $user_data, $key );

    // Return false to prevent WordPress from sending the default plain-text email
    return false;
}

/* -------------------------------------------------------------------------
 *  CUSTOM LOGIN PAGE BRANDING
 * ------------------------------------------------------------------------- */

// 1. Change the Logo Image and Button Colors using CSS
add_action( 'login_enqueue_scripts', 'captaincore_login_stylesheet' );
function captaincore_login_stylesheet() {
    $config = \CaptainCore\Configurations::get();
    
    // Fetch settings or set defaults
    $logo_url      = ! empty( $config->logo ) ? $config->logo : '';
    $brand_color   = ! empty( $config->colors->primary ) ? $config->colors->primary : '#0073aa'; // Default WP Blue
    $accent_color  = ! empty( $config->colors->accent ) ? $config->colors->accent : '#f0f0f1';
    
    ?>
    <style type="text/css">
        /* Background Styling */
        body.login {
            background-color: #f7fafc; /* Optional: Change page background */
        }

        /* Custom Logo */
        #login h1 a, .login h1 a {
            background-image: url(<?php echo esc_url( $logo_url ); ?>);
            height: 80px;
            width: 320px;
            background-size: contain;
            background-repeat: no-repeat;
            background-position: center;
            padding-bottom: 30px;
        }

        /* Primary Buttons (Login, Save Password, Generate) */
        .wp-core-ui .button-primary {
            background-color: <?php echo esc_attr( $brand_color ); ?> !important;
            border-color: <?php echo esc_attr( $brand_color ); ?> !important;
            text-shadow: none !important;
            box-shadow: none !important;
            transition: opacity 0.3s ease;
        }
        .wp-core-ui .button-primary:hover,
        .wp-core-ui .button-primary:focus {
            opacity: 0.9;
        }

        /* Secondary Buttons */
        .wp-core-ui .button-secondary {
            color: <?php echo esc_attr( $brand_color ); ?> !important;
            border-color: <?php echo esc_attr( $brand_color ); ?> !important;
        }

        /* Links (Lost Password, Back to Site) */
        .login #nav a, .login #backtoblog a {
            color: #718096 !important;
            transition: color 0.3s ease;
        }
        .login #nav a:hover, .login #backtoblog a:hover {
            color: <?php echo esc_attr( $brand_color ); ?> !important;
        }

        /* Form Input Focus */
        input[type=text]:focus, 
        input[type=password]:focus, 
        input[type=email]:focus {
            border-color: <?php echo esc_attr( $brand_color ); ?> !important;
            box-shadow: 0 0 0 1px <?php echo esc_attr( $brand_color ); ?> !important;
        }
    </style>
    <?php
}

// 2. Change the Logo Link URL (Clicking logo goes to homepage instead of wordpress.org)
add_filter( 'login_headerurl', 'captaincore_login_logo_url' );
function captaincore_login_logo_url() {
    return home_url();
}

// 3. Change the Logo Title Text
add_filter( 'login_headertext', 'captaincore_login_logo_url_title' );
function captaincore_login_logo_url_title() {
    return get_bloginfo( 'name' );
}

function captaincore_head_content() {
    ob_start();
    do_action('wp_head');
    return ob_get_clean();
}

function captaincore_header_content_extracted() {
	$output = "<script type='text/javascript'>\n/* <![CDATA[ */\n";
	$head = captaincore_head_content();
	preg_match_all('/(var wpApiSettings.+)/', $head, $results );
	if ( isset( $results ) && $results[0] ) {
		foreach( $results[0] as $match ) {
			$output = $output . $match . "\n";
		}
	}
	if ( ( ! isset( $results ) || ! $results[0] ) && is_user_logged_in() ) {
		$wpApiSettings = json_encode( [
			'root'  => esc_url_raw( rest_url() ),
			'nonce' => wp_create_nonce( 'wp_rest' )
		] );
		$output = $output . "var wpApiSettings = {$wpApiSettings};\n";
	}
	$output = $output . "</script>\n";
	preg_match_all('/(<link rel="(icon|apple-touch-icon).+)/', $head, $results );
	if ( isset( $results ) && $results[0] ) {
		foreach( $results[0] as $match ) {
			$output = $output . $match . "\n";
		}
	}
	echo $output;
}

function captaincore_footer_content() {
    ob_start();
    do_action( 'wp_footer' );
    return ob_get_clean();
}

function captaincore_footer_content_extracted() {
	$output = [];
	$footer = captaincore_footer_content();
	preg_match_all('/<p id="user_switching_switch_on"[^>]+><a href="([^"]+)"[^>]*>(.+?)<\/a><\/p>/', $footer, $results );
	if ( isset( $results ) && $results[1] ) {
		foreach( $results[1] as $match ) {
			$output[] = $match;
		}
	}
	if ( isset( $results ) && $results[2] ) {
		foreach( $results[2] as $match ) {
			$output[] = $match;
		}
	}
	if ( empty( $output ) ) {
		return json_encode( [
			"switch_to_link" => "",
			"switch_to_text" => ""
		] );
	}
	return json_encode( [
		"switch_to_link" => html_entity_decode( $output[0] ),
		"switch_to_text" => $output[1]
	] );
}