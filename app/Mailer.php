<?php 

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mailer {

    static function prepare() {
        if ( ! defined( 'CAPTAINCORE_CUSTOM_DOMAIN' ) ) {
            return;
        }

        $account_portal = AccountPortals::current();
        $configurations = empty( $account_portal->configurations ) ? (object) [] : json_decode( $account_portal->configurations );
        if ( empty( $configurations->emails ) ) {
            return;
        }

        define( 'GRAVITYSMTP_GENERIC_ENCRYPTION_TYPE', $configurations->emails->encryption_type );
        define( 'GRAVITYSMTP_GENERIC_HOST', $configurations->emails->host );
        define( 'GRAVITYSMTP_GENERIC_PORT', $configurations->emails->port );
        define( 'GRAVITYSMTP_GENERIC_AUTH', true );
        define( 'GRAVITYSMTP_GENERIC_AUTH_TLS', $configurations->emails->auth_tls );
        define( 'GRAVITYSMTP_GENERIC_USERNAME', $configurations->emails->username );
        define( 'GRAVITYSMTP_GENERIC_PASSWORD', $configurations->emails->password );
        define( 'GRAVITYSMTP_GENERIC_FROM_EMAIL', $configurations->emails->from_email );
        define( 'GRAVITYSMTP_GENERIC_FORCE_FROM_EMAIL', true );
        define( 'GRAVITYSMTP_GENERIC_FROM_NAME', $configurations->emails->from_name );
        define( 'GRAVITYSMTP_GENERIC_FORCE_FROM_NAME', true );
        define( 'GRAVITYSMTP_GENERIC_ENABLED', true );
    }

    static public function send( $email = "", $subject = "", $content = "", $extra_headers = [] ) {
        self::prepare();
        $headers = array_merge( ["Content-Type: text/html; charset=UTF-8"], $extra_headers );
        wp_mail( $email, $subject, $content, $headers );
    }

    /* -------------------------------------------------------------------------
     *  HELPER: Generate Billing Address HTML
     * ------------------------------------------------------------------------- */
    private static function get_billing_address_html( $order ) {
        $address = $order->get_address( 'billing' );
        
        // Construct City/State/Zip line conditionally
        $city_state_zip = '';
        if ( ! empty( $address['city'] ) ) {
            $city_state_zip .= $address['city'];
            if ( ! empty( $address['state'] ) ) {
                $city_state_zip .= ', ' . $address['state'];
            }
            if ( ! empty( $address['postcode'] ) ) {
                $city_state_zip .= ' ' . $address['postcode'];
            }
        } else {
            // Fallback if city is empty but we have state/zip
            if ( ! empty( $address['state'] ) || ! empty( $address['postcode'] ) ) {
                $city_state_zip .= trim( $address['state'] . ' ' . $address['postcode'] );
            }
        }

        // Build the full address array, filtering out empty values
        $lines = array_filter([
            ( $address['company'] ) ? $address['company'] : '',
            ( $address['first_name'] || $address['last_name'] ) ? $address['first_name'] . ' ' . $address['last_name'] : '',
            $address['address_1'],
            $address['address_2'],
            trim( $city_state_zip ), // Ensure we don't have a line with just whitespace
            WC()->countries->countries[ $address['country'] ] ?? $address['country']
        ]);

        $formatted_address = implode( '<br>', $lines );

        return "
            <div style='text-align: left; margin-top: 30px; border-top: 1px solid #E3E7EE; padding-top: 20px;'>
                <h4 style='margin: 0 0 10px; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Billing Address</h4>
                <p style='margin: 0; font-size: 14px; color: #565C66; line-height: 1.5;'>{$formatted_address}</p>
            </div>
        ";
    }

    /* -------------------------------------------------------------------------
     *  HELPER: Generate Line Items HTML
     * ------------------------------------------------------------------------- */
    private static function get_line_items_html( $order, $brand_color ) {
        $items_html = '';
        $account_id = $order->get_meta( 'captaincore_account_id' );

        foreach ( $order->get_items() as $item_id => $item ) {
            $product_name = $item->get_name();
            $qty          = $item->get_quantity();
            $total_price  = wc_price( $item->get_total(), array( 'currency' => $order->get_currency() ) );
            
            if ( $qty > 1 ) {
                $product_name .= " x {$qty}";
            }

            $meta_data             = $item->get_meta_data();
            $details               = '';
            $is_managed_sites_item = false;

            // Check if Product Name indicates this is the managed sites item
            if ( strpos( $product_name, "Managed WordPress sites" ) !== false ) {
                $is_managed_sites_item = true;
            }

            foreach ( $meta_data as $meta ) {
                if ( $meta->key === 'Details' ) {
                    $details = '<div style="font-size: 12px; color: #666D7A; margin-top: 4px;">' . nl2br( $meta->value ) . '</div>';
                    
                    // Check if the Details meta indicates this is the managed sites item
                    if ( strpos( $meta->value, "Managed WordPress sites" ) !== false ) {
                        $is_managed_sites_item = true;
                    }
                }
            }

            // Expand Managed WordPress sites details if flag was set by Name or Meta
            if ( $is_managed_sites_item && $account_id ) {
                $sites = \CaptainCore\Sites::where( [ "account_id" => $account_id, "status" => "active" ] );
                $maintenance_sites = [];
                foreach ( $sites as $site ) {
                    // Filter for sites that are not using the default provider (ID 1)
                    if ( ! empty( $site->provider_id ) && ( $site->provider_id != "1" ) ) {
                        $maintenance_sites[] = $site->name;
                    }
                }
                if ( ! empty( $maintenance_sites ) ) {
                    sort($maintenance_sites);
                    $site_list_html = implode(", ", $maintenance_sites);
                    $count = count($maintenance_sites);
                    $details .= "<div style='font-size: 12px; color: #666D7A; margin-top: 8px; line-height: 1.5em;'><strong>{$count} Sites Included:</strong><br/>{$site_list_html}</div>";
                }
            }

            $items_html .= "
            <tr>
                <td style='padding: 12px 0; border-bottom: 1px solid #E3E7EE; text-align: left;'>
                    <div style='font-weight: 600; color: #15181D;'>{$product_name}</div>
                    {$details}
                </td>
                <td style='padding: 12px 0; border-bottom: 1px solid #E3E7EE; font-family: \"JetBrains Mono\", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; text-align: right; vertical-align: top; color: #15181D; width: 1%; white-space: nowrap;'>
                    {$total_price}
                </td>
            </tr>";
        }

        $total = $order->get_formatted_order_total();

        return "
        <h3 style='margin: 0 0 15px; font-size: 14px; text-transform: uppercase; letter-spacing: 0.05em; color: #A3ACB9; text-align: left;'>Details</h3>
        <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
            {$items_html}
            <tr>
                <td style='padding-top: 15px; padding-right: 15px; font-weight: 700; color: #15181D; text-align: right;'>Total</td>
                <td style='font-family: \"JetBrains Mono\", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; padding-top: 15px; font-weight: 700; color: {$brand_color}; text-align: right; font-size: 16px; white-space: nowrap;'>{$total}</td>
            </tr>
        </table>";
    }

    /* -------------------------------------------------------------------------
     *  CHAT: unread operator replies (ChatNotify::send)
     *  $replies are chat_messages rows; $files maps message id => attachments.
     *  $reply_address '' means replies by email are not set up: the email
     *  then only links to the conversation.
     * ------------------------------------------------------------------------- */
    // $can_open: chat is on for the customer, so the email links to the
    // conversation. Without it, replying to the email is the way back.
    // $earlier: the comments before these replies, newest first
    // (ChatNotify::earlier), shown smaller under the button for context.
    // $to: the address it goes to (the customer's when empty), $cc: the
    // conversation's participants (ChatNotify::send decides both).
    static public function send_chat_replies( $user, $conversation, $replies, $files, $reply_address, $can_open = true, $message_id = '', $earlier = [], $to = '', $cc = [] ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_name   = get_bloginfo( 'name' );
        $id          = (int) $conversation->chat_conversation_id;
        $relay       = ( $conversation->kind ?? 'chat' ) === 'relay';
        $link        = esc_url( home_url( '/account/' . ( $relay ? 'ai-relay/' : 'chat/' ) . $id ) );
        $names       = array_values( array_unique( array_map( fn( $r ) => (string) $r->author_name, $replies ) ) );
        $who         = $names[0] !== '' ? $names[0] : $site_name;
        // Same subject on every email of a conversation, so mail apps thread them.
        $topic       = \CaptainCore\Chat::email_topic( (string) $conversation->subject );
        $opened      = strtotime( (string) $conversation->created_at . ' UTC' );
        $opened_on   = $opened ? wp_date( wp_date( 'Y', $opened ) === wp_date( 'Y' ) ? 'M j' : 'M j, Y', $opened ) : '';

        $items = '';
        foreach ( $replies as $r ) {
            $body     = \CaptainCore\Chat::markdown_html( (string) $r->body );
            $author   = esc_html( (string) $r->author_name !== '' ? (string) $r->author_name : $site_name );
            $when     = esc_html( wp_date( 'M j, g:i a', strtotime( $r->created_at . ' UTC' ) ) );
            $attached = '';
            foreach ( $files[ (int) $r->chat_message_id ] ?? [] as $f ) {
                // Images and videos as pictures (a video's frame carries a
                // play button and opens the conversation to watch it).
                $thumb = ( ! empty( $f['inline'] ) || ! empty( $f['video'] ) ) ? \CaptainCore\Chat::email_thumb( (int) $f['id'] ) : null;
                if ( $thumb ) {
                    $img = "<img src='" . esc_url( $thumb['url'] ) . "' width='{$thumb['width']}' height='{$thumb['height']}' alt='" . esc_attr( ( ! empty( $f['video'] ) ? 'Video: ' : '' ) . $f['name'] ) . "' style='display: block; width: {$thumb['width']}px; max-width: 100%; height: auto; border: 0; border-radius: 8px;'>";
                    $attached .= "<div style='margin-top: 10px;'>" . ( $can_open ? "<a href='{$link}' style='text-decoration: none;'>{$img}</a>" : $img ) . "</div>";
                    if ( ! empty( $f['video'] ) ) {
                        $attached .= "<div style='margin-top: 6px; font-size: 13px; color: #666D7A;'>&#127916; " . esc_html( $f['name'] ) . ( $can_open ? " &middot; <a href='{$link}' style='color: {$brand_color};'>Watch in the conversation</a>" : '' ) . "</div>";
                    }
                    continue;
                }
                $attached .= "<div style='margin-top: 8px; font-size: 13px; color: #666D7A;'>&#128206; " . esc_html( $f['name'] ) . "</div>";
            }
            // Linked CaptainCore logs: title, site and date, then the entry.
            foreach ( \CaptainCore\Chat::logs_for( [ $r ] )[ (int) $r->chat_message_id ] ?? [] as $lg ) {
                if ( ! empty( $lg['missing'] ) ) {
                    continue;
                }
                $meta      = esc_html( implode( ' · ', array_filter( [ $lg['site_name'], wp_date( 'M j, Y', $lg['created_at'] ) ] ) ) );
                $attached .= "<div style='margin-top: 10px; padding: 12px 14px; background-color: #ffffff; border: 1px solid #E3E8EE; border-radius: 8px;'>
                    <div style='font-size: 12px; color: #666D7A; margin-bottom: 4px;'>&#128203; Log &middot; {$meta}</div>
                    <div style='font-size: 14px; font-weight: 700; color: #15181D; margin-bottom: 4px;'>" . esc_html( $lg['title'] ) . "</div>
                    <div style='font-size: 14px; line-height: 1.5; color: #15181D;'>" . \CaptainCore\Chat::markdown_html( mb_substr( (string) $lg['body'], 0, 2000 ) ) . "</div>
                </div>";
            }
            $items .= "
                <div style='margin-bottom: 18px; padding: 16px 18px; background-color: #F5F7FA; border-radius: 10px; text-align: left;'>
                    <div style='font-size: 13px; color: #666D7A; margin-bottom: 6px;'><strong style='color: #15181D;'>{$author}</strong> &middot; {$when}</div>
                    <div style='font-size: 15px; line-height: 1.6; color: #15181D;'>{$body}</div>
                    {$attached}
                </div>";
        }
        $how = $reply_address !== ''
            ? ( $can_open ? 'Reply to this email to answer, or open the ' . ( $relay ? 'request' : 'conversation' ) . '.' : 'Reply to this email to answer.' )
            : 'Open the ' . ( $relay ? 'request' : 'conversation' ) . ' to reply.';
        $button = $can_open ? "
            <div style='text-align: center;'>
                <a href='{$link}' style='display: inline-block; background-color: {$brand_color}; color: #ffffff; text-decoration: none; font-weight: 700; font-size: 15px; padding: 12px 24px; border-radius: 8px;'>" . ( $relay ? 'Open request' : 'Open conversation' ) . "</a>
            </div>" : '';
        $history = '';
        foreach ( $earlier as $r ) {
            $text  = trim( (string) $r->body );
            $cut   = mb_strlen( $text ) > \CaptainCore\ChatNotify::EARLIER_CHARS;
            if ( $cut ) {
                $text = mb_substr( $text, 0, \CaptainCore\ChatNotify::EARLIER_CHARS );
                $text = preg_replace( '/\s+\S*$/u', '', $text ) . '…';
            }
            $name  = (string) $r->author_name !== '' ? (string) $r->author_name : ( $r->author_kind === 'customer' ? (string) $user->display_name : $site_name );
            $when  = esc_html( wp_date( 'M j, g:i a', strtotime( $r->created_at . ' UTC' ) ) );
            $more  = $cut && $can_open ? " <a href='{$link}' style='color: {$brand_color};'>Read the rest</a>" : '';
            $chips = '';
            foreach ( $files[ (int) $r->chat_message_id ] ?? [] as $f ) {
                $chips .= "<div style='margin-top: 6px; font-size: 12px; color: #666D7A;'>&#128206; " . esc_html( $f['name'] ) . "</div>";
            }
            $history .= "
                <div style='margin-bottom: 14px; padding: 2px 0 2px 14px; border-left: 3px solid #E3E7EE; text-align: left;'>
                    <div style='font-size: 12px; color: #666D7A; margin-bottom: 4px;'><strong style='color: #565C66;'>" . esc_html( $name ) . "</strong> &middot; {$when}</div>
                    <div style='font-size: 14px; line-height: 1.5; color: #565C66;'>" . ( $text !== '' ? \CaptainCore\Chat::markdown_html( $text ) : '' ) . "{$more}</div>
                    {$chips}
                </div>";
        }
        if ( $history !== '' ) {
            $history = "
            <div style='margin-top: 32px; padding-top: 20px; border-top: 1px solid #E3E7EE;'>
                <div style='font-size: 11px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: #A3ACB9; text-align: left; margin-bottom: 14px;'>Earlier in this conversation</div>
                {$history}
            </div>";
        }
        // A conversation an operator started: nothing from the customer yet.
        $started = empty( $conversation->last_customer_at ) && ! (int) $conversation->notified_message_id;

        $content_html = "
            <div style='font-size: 11px; color: #A3ACB9; text-align: center; margin: -20px 0 20px;'>" . esc_html( \CaptainCore\ChatNotify::MARKER ) . "</div>
            {$items}
            <p style='margin: 24px 0 18px; font-size: 14px; color: #666D7A; text-align: center;'>{$how}</p>
            {$button}
            {$history}";

        $host    = wp_parse_url( home_url(), PHP_URL_HOST );
        $headers = [ "References: <chat-{$id}@{$host}>", "In-Reply-To: <chat-{$id}@{$host}>" ];
        if ( $cc ) {
            $headers[] = 'Cc: ' . implode( ', ', $cc );
        }
        if ( $reply_address !== '' ) {
            $headers[] = 'Reply-To: ' . str_replace( [ '"', "\r", "\n" ], '', $site_name ) . " <{$reply_address}>";
        }
        // Signed Message-Id (ChatNotify::message_id): a reply's In-Reply-To
        // then proves it answers this email, even from a mailbox the
        // customer's address forwards to. API connectors pass it on as a
        // header; PHPMailer would add its own too, so it takes ours instead.
        $set_id = null;
        if ( $message_id !== '' ) {
            $headers[] = "Message-ID: <{$message_id}>";
            $set_id    = self::message_id_setter( $message_id );
            add_action( 'phpmailer_init', $set_id, 999 );
        }
        self::send_email_with_layout(
            $to !== '' ? $to : $user->user_email,
            "[{$site_name}] {$topic}",
            $started ? "{$who} sent you a message" : ( count( $replies ) === 1 ? "{$who} replied" : "{$who} sent " . count( $replies ) . ' replies' ),
            $started ? $topic : ( $opened_on !== '' ? "In your conversation from {$opened_on}" : '' ),
            $content_html,
            $headers,
            '',
            false
        );
        if ( $set_id ) {
            remove_action( 'phpmailer_init', $set_id, 999 );
        }
    }

    /**
     * A phpmailer_init callback that makes $message_id the email's one
     * Message-ID: PHPMailer generates its own and would also keep ours as a
     * custom header, leaving two.
     */
    static public function message_id_setter( $message_id ) {
        return function ( $phpmailer ) use ( $message_id ) {
            $phpmailer->MessageID = "<{$message_id}>";
            $keep = array_filter( $phpmailer->getCustomHeaders(), fn( $h ) => strcasecmp( (string) $h[0], 'Message-ID' ) !== 0 );
            $phpmailer->clearCustomHeaders();
            foreach ( $keep as $h ) {
                $phpmailer->addCustomHeader( $h[0], $h[1] );
            }
        };
    }

    /**
     * Dark mode for every email the layout sends.
     *
     * Mail apps that follow the reader's dark mode (Apple Mail on Mac, iPhone and
     * iPad, Outlook for Mac and iOS, Thunderbird, most web views) apply this. The
     * emails are built from inline styles with one small palette, so the rules
     * match those inline colours and swap each for its dark counterpart. No
     * caller needs dark mode classes, and a colour outside the palette (the
     * tinted status badges) keeps its light look, which still reads on dark.
     * Blog posts also carry Anchor Blocks' email markup, whose inline colours
     * are written without a space (color:#1a2744), so both spellings match.
     * Gmail and Missive ignore it and darken the email themselves, which is
     * why the logo is built from a mark and live text (see logo_html()).
     */
    private static function dark_mode_css( $brand_color, $accent, $has_dark_logo = false, $has_dark_mark = false ) {
        $brand  = preg_match( '/^#[0-9a-f]{3,8}$/i', (string) $brand_color ) ? $brand_color : '#123E8C';
        $accent = preg_match( '/^#[0-9a-f]{3,8}$/i', (string) $accent ) ? $accent : '#5C97F7';
        $text   = fn( $hex ) => "[style*='color: {$hex}' i]:not([style*='background-color: {$hex}' i]), [style*='color:{$hex}' i]:not([style*='background-color:{$hex}' i]):not([style*='background:{$hex}' i])";
        // Only swap logos when there is a dark one to swap in, or the header goes blank.
        $logo_swap = $has_dark_logo ? "
                .cc-logo-light { display: none !important; }
                .cc-logo-dark { display: inline-block !important; }" : '';
        $logo_swap .= $has_dark_mark ? "
                .cc-mark-light { display: none !important; }
                .cc-mark-dark { display: block !important; }" : '';
        return "<style>
            :root { color-scheme: light dark; supported-color-schemes: light dark; }
            @media (prefers-color-scheme: dark) {
                .cc-body, body.cc-body { background-color: #0F1115 !important; }
                .cc-card, .cc-card [style*='background-color: #ffffff' i] { background-color: #1A1D23 !important; }
                .cc-card { box-shadow: none !important; }
                .cc-card [style*='background-color: #F5F7FA' i], .cc-card [style*='background: #F5F7FA' i],
                .cc-card [style*='background: #F4F6F9' i], .cc-card [style*='background-color: #EDF0F5' i] { background-color: #262A32 !important; }
                [style*='#E3E7EE' i] { border-color: #2E333B !important; }
                {$text('#15181D')} { color: #F1F3F6 !important; }
                {$text('#565C66')} { color: #C9CED6 !important; }
                {$text('#666D7A')} { color: #A9B0BB !important; }
                {$text($brand)}, {$text('#123E8C')} { color: {$accent} !important; }
                .cc-card a:not([style*='background' i]) { color: {$accent} !important; }
                .cc-card [style*='background:#fff;' i], .cc-card [style$='background:#fff' i], .cc-card [style*='background:#ffffff' i],
                .cc-card [style*='background:#f8fafc' i] { background: #262A32 !important; }
                .cc-card [style*='#e4e9f0' i] { border-color: #2E333B !important; }
                {$text('#1a2744')} { color: #F1F3F6 !important; }
                {$text('#2d3f52')}, {$text('#3d5166')} { color: #C9CED6 !important; }
                {$text('#6b7f94')} { color: #A9B0BB !important; }
                .cc-brand-name { color: #F1F3F6 !important; }{$logo_swap}
            }
        </style>";
    }

    private static function uses_logo_images( $config ) {
        // A configured mark wins: it is the only logo Gmail and Missive can show on dark.
        return empty( $config->email_mark ) && ! empty( $config->email_logo_dark );
    }

    /**
     * The logo above the card.
     *
     * The header is the brand mark (email_mark, else the dashboard logo) beside
     * the site name as live text. A wordmark baked into an image can't follow
     * dark mode in Gmail or Missive, which darken the email themselves and
     * leave dark lettering on a dark background, while live text gets
     * recoloured like everything else. Pick a mark colour that reads on light
     * and dark; email_mark_dark swaps in a lighter one where dark mode styles
     * run (Apple Mail, iOS). Only without an email_mark does a configured
     * email_logo / email_logo_dark pair of images take over.
     */
    private static function logo_html( $config, $site_url, $site_name ) {
        if ( self::uses_logo_images( $config ) ) {
            $logo_dark = esc_url( $config->email_logo_dark );
            $logo_url = esc_url( $config->email_logo ?? $config->logo ?? '' );
            return "<a href='{$site_url}' target='_blank' class='cc-logo-light' style='display: inline-block; text-decoration: none;'><img src='{$logo_url}' alt='{$site_name}' style='max-height: 40px; width: auto; border: 0;'></a>"
                . "<a href='{$site_url}' target='_blank' class='cc-logo-dark' style='display: none; mso-hide: all; text-decoration: none;'><img src='{$logo_dark}' alt='{$site_name}' style='max-height: 40px; width: auto; border: 0;'></a>";
        }
        $url = function ( $src ) {
            $src = (string) $src;
            if ( $src !== '' && ! preg_match( '#^https?://#i', $src ) ) {
                $src = home_url( $src ); // The default logo is a site-relative path.
            }
            return esc_url( $src );
        };
        // email_mark is the bare symbol from the wordmark (no app tile), with
        // an optional email_mark_dark for apps that follow dark mode.
        $mark      = $url( $config->email_mark ?? $config->logo ?? '' );
        $mark_dark = $url( $config->email_mark_dark ?? '' );
        $img       = fn( $src, $class, $style = '' ) => "<img src='{$src}' alt='' width='34' height='34' class='{$class}' style='{$style}width: 34px; height: 34px; border: 0;'>";
        $mark_html = '';
        if ( $mark !== '' ) {
            $mark_html = $img( $mark, 'cc-mark-light', 'display: block; ' );
            if ( $mark_dark !== '' ) {
                $mark_html .= $img( $mark_dark, 'cc-mark-dark', 'display: none; mso-hide: all; ' );
            }
            $mark_html = "<td style='padding: 0 11px 0 0; vertical-align: middle;'><a href='{$site_url}' target='_blank' style='text-decoration: none;'>{$mark_html}</a></td>";
        }
        return "<table role='presentation' border='0' cellpadding='0' cellspacing='0' align='center' style='margin: 0 auto;'><tr>{$mark_html}"
            // Plain text so mail apps that darken the email recolour it like body text.
            . "<td style='vertical-align: middle; font-size: 23px; font-weight: 600; letter-spacing: -0.3px;'><span class='cc-brand-name' style='color: #15181D;'>{$site_name}</span></td>"
            . "</tr></table>";
    }

    /* -------------------------------------------------------------------------
     *  CORE TEMPLATE WRAPPER
     * ------------------------------------------------------------------------- */
    private static function send_email_with_layout( $to, $subject, $headline, $subheadline, $main_content_html, $extra_headers = [], $unsubscribe_url = '', $show_support_footer = true ) {
        self::prepare();

        // The heading slots are plain text in every caller, but several carry a
        // site, account or subscription name a customer can set, and these go to
        // staff. Escaping here means no caller has to remember.
        // $main_content_html is deliberately markup and is left alone, and
        // $subject is NOT escaped here - it is also the real mail subject, which
        // wp_mail() sends as text. It is escaped at the <title> sink instead.
        $headline    = esc_html( (string) $headline );
        $subheadline = esc_html( (string) $subheadline );
        $subject_html = esc_html( (string) $subject );

        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_url    = esc_url( home_url() );
        $site_name   = esc_html( get_bloginfo( 'name' ) );
        $logo_images = self::uses_logo_images( $config );
        $dark_css    = self::dark_mode_css( $brand_color, $config->colors->accent ?? '#5C97F7', $logo_images, ! $logo_images && ! empty( $config->email_mark_dark ) );
        $logo_html   = self::logo_html( $config, $site_url, $site_name );

        // Build unsubscribe link if provided
        $unsubscribe_html = '';
        if ( ! empty( $unsubscribe_url ) ) {
            $unsubscribe_html = "<p style='margin: 5px 0 0;'><a href='{$unsubscribe_url}' style='color: #A3ACB9; text-decoration: underline;'>Unsubscribe</a></p>";
        }

        // Build support footer if enabled
        $support_footer_html = '';
        if ( $show_support_footer ) {
            $admin_email = get_option('admin_email');
            $support_footer_html = "
                            <!-- Internal Footer Area -->
                            <tr>
                                <td style='padding: 30px 40px; background-color: #F5F7FA; border-top: 1px solid #E3E7EE; text-align: center;'>
                                    <p style='margin: 0; font-size: 14px; color: #666D7A;'>
                                        Questions? <a href='mailto:{$admin_email}' style='color: {$brand_color}; text-decoration: none;'>Contact Support</a>
                                    </p>
                                </td>
                            </tr>";
        }

        $message = "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='UTF-8'>
            <meta name='viewport' content='width=device-width, initial-scale=1.0'>
            <meta name='color-scheme' content='light dark'>
            <meta name='supported-color-schemes' content='light dark'>
            <title>{$subject_html}</title>
            <link href='https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;800&display=swap' rel='stylesheet'>
            {$dark_css}
        </head>
        <body class='cc-body' style='margin: 0; padding: 0; background-color: #F5F7FA; font-family: \"Plus Jakarta Sans\", -apple-system, BlinkMacSystemFont, \"Segoe UI\", Roboto, Helvetica, Arial, sans-serif; color: #565C66;'>
            <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%' class='cc-body'>
                <tr>
                    <td style='padding: 40px 20px; text-align: center;'>

                        <div style='margin-bottom: 30px;'>
                            {$logo_html}
                        </div>

                        <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%' class='cc-card' style='max-width: 700px; margin: 0 auto; background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 14px; box-shadow: 0 1px 4px rgba(18, 25, 40, 0.07); overflow: hidden;'>

                            <!-- Header Area -->
                            <tr>
                                <td style='padding: 40px; text-align: center; background-color: #ffffff; border-bottom: 1px solid #E3E7EE;'>
                                    <h1 style='margin: 0 0 10px; font-size: 24px; font-weight: 800; letter-spacing: -0.5px; color: #15181D;'>{$headline}</h1>
                                    <p style='margin: 0; font-size: 16px; color: #666D7A;'>{$subheadline}</p>
                                </td>
                            </tr>

                            <!-- Main Content Area -->
                            <tr>
                                <td style='padding: 40px;'>
                                    {$main_content_html}
                                </td>
                            </tr>
                            {$support_footer_html}
                        </table>

                        <div style='margin-top: 30px; font-size: 12px; color: #A3ACB9;'>
                             <p style='margin: 0;'><a href='{$site_url}' style='color: #A3ACB9; text-decoration: none;'>{$site_name}</a></p>
                             {$unsubscribe_html}
                        </div>

                    </td>
                </tr>
            </table>
        </body>
        </html>
        ";

        self::send( $to, $subject, $message, $extra_headers );
    }

    /* -------------------------------------------------------------------------
     *  STANDARD INVOICE (Success/Pending)
     * ------------------------------------------------------------------------- */
    static public function send_order_invoice( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_name   = get_bloginfo( 'name' );

        $total        = $order->get_formatted_order_total();
        $date         = $order->get_date_created()->date( 'F j, Y' );
        $pay_link     = captaincore_get_checkout_payment_url( $order->get_checkout_payment_url() );
        $billing      = $order->get_address( 'billing' );
        $email        = $billing['email'];
        
        if ( empty( $email ) ) {
             $user  = get_user_by( 'id', $order->get_customer_id() );
             $email = $user->user_email;
        }

        $account_id = $order->get_meta( 'captaincore_account_id' );
        if ( $account_id ) {
            $account = ( new Accounts )->get( $account_id );
            if ( $account ) {
                $plan = json_decode( $account->plan );
                if ( ! empty( $plan->additional_emails ) ) {
                    $email .= ", {$plan->additional_emails}";
                }
            }
        }

        $items_html   = self::get_line_items_html( $order, $brand_color );
        $billing_html = self::get_billing_address_html( $order );

        $content_html = "
            <div style='text-align: center; margin-bottom: 40px;'>
                <div style='font-family: \"JetBrains Mono\", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; margin-bottom: 20px; font-size: 36px; font-weight: 700; color: {$brand_color};'>{$total}</div>
                <table role='presentation' border='0' cellpadding='0' cellspacing='0' style='margin: 0 auto;'>
                    <tr>
                        <td style='border-radius: 10px; background-color: {$brand_color};'>
                            <a href='{$pay_link}' target='_blank' style='border: 1px solid {$brand_color}; border-radius: 10px; color: #ffffff; display: inline-block; font-size: 16px; font-weight: 600; padding: 12px 30px; text-decoration: none;'>Pay Invoice &rarr;</a>
                        </td>
                    </tr>
                </table>
            </div>
            {$items_html}
            {$billing_html}
        ";

        self::send_email_with_layout( $email, "Invoice #{$order_id} from {$site_name}", "Invoice #{$order_id}", $date, $content_html );
    }

    /* -------------------------------------------------------------------------
     *  PAYMENT FAILED NOTICE
     * ------------------------------------------------------------------------- */
    static public function send_failed_payment_notice( $account_id, $orders ) {
        if ( empty( $orders ) ) return;

        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_name   = get_bloginfo( 'name' );
        $admin_email = get_option( 'admin_email' );
        
        $headers = [ "Bcc: $admin_email", "Reply-To: $admin_email" ];

        $account   = ( new Accounts )->get( $account_id );
        $plan      = json_decode( $account->plan );
        $email     = '';

        // SINGLE FAILED ORDER
        if ( count( $orders ) === 1 ) {
            $order        = $orders[0];
            $order_id     = $order->get_id();
            $pay_link     = captaincore_get_checkout_payment_url( $order->get_checkout_payment_url() );
            $total        = $order->get_formatted_order_total();
            $date         = $order->get_date_created()->date( 'F j, Y' );
            $billing      = $order->get_address( 'billing' );
            $email        = $billing['email'];

            if ( empty( $email ) ) {
                $user  = get_user_by( 'id', $plan->billing_user_id );
                $email = $user->user_email;
            }
            if ( ! empty( $plan->additional_emails ) ) {
                $email .= ", {$plan->additional_emails}";
            }

            $items_html   = self::get_line_items_html( $order, $brand_color );
            $billing_html = self::get_billing_address_html( $order );

            $intro_html = "<div style='text-align: center; margin-bottom: 20px; color: #BF3B2E; font-weight: 600;'>Payment Failed</div>";

            $content_html = "
                {$intro_html}
                <div style='text-align: center; margin-bottom: 40px;'>
                    <div style='font-family: \"JetBrains Mono\", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; margin-bottom: 20px; font-size: 36px; font-weight: 700; color: {$brand_color};'>{$total}</div>
                    <table role='presentation' border='0' cellpadding='0' cellspacing='0' style='margin: 0 auto;'>
                        <tr>
                            <td style='border-radius: 10px; background-color: {$brand_color};'>
                                <a href='{$pay_link}' target='_blank' style='border: 1px solid {$brand_color}; border-radius: 10px; color: #ffffff; display: inline-block; font-size: 16px; font-weight: 600; padding: 12px 30px; text-decoration: none;'>Pay Invoice &rarr;</a>
                            </td>
                        </tr>
                    </table>
                </div>
                {$items_html}
                {$billing_html}
            ";

            self::send_email_with_layout( 
                $email, 
                "Payment Failed: Invoice #{$order_id}", 
                "Invoice #{$order_id}", 
                $date, 
                $content_html,
                $headers
            );

        } else {
            // MULTIPLE FAILED ORDERS
            $order    = $orders[0];
            $billing  = $order->get_address( 'billing' );
            $email    = $billing['email'];
            if ( empty( $email ) ) {
                $user  = get_user_by( 'id', $plan->billing_user_id );
                $email = $user->user_email;
            }
            if ( ! empty( $plan->additional_emails ) ) {
                $email .= ", {$plan->additional_emails}";
            }
            
            $billing_html = self::get_billing_address_html( $order );
            $order_list_html = "";

            foreach ( $orders as $o ) {
                $pay_link = captaincore_get_checkout_payment_url( $o->get_checkout_payment_url() );
                $total    = $o->get_formatted_order_total();
                $date     = $o->get_date_created()->date('F j, Y');
    
                $order_list_html .= "
                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 15px;'>
                    <table width='100%'>
                        <tr>
                            <td style='vertical-align: middle; text-align: left;'>
                                <div style='font-weight: 700; color: #15181D; font-size: 16px;'>Order #{$o->get_id()}</div>
                                <div style='color: #666D7A; font-size: 14px;'>{$date}</div>
                            </td>
                            <td style='vertical-align: middle; text-align: right;'>
                                <div style='font-weight: 700; color: {$brand_color}; font-size: 16px; margin-bottom: 8px;'>{$total}</div>
                                <a href='{$pay_link}' style='font-size: 14px; font-weight: 600; color: {$brand_color}; text-decoration: none;'>Pay Now &rarr;</a>
                            </td>
                        </tr>
                    </table>
                </div>";
            }

            $intro_text = "<p style='margin-bottom: 25px; line-height: 1.6;'>Multiple payments have failed for account <strong>{$account->name}</strong>. Please review below.</p>";

            self::send_email_with_layout( 
                $email, 
                "Action Required: Failed Payments", 
                "Payment Failed", 
                "Multiple Orders", 
                $intro_text . $order_list_html . $billing_html,
                $headers
            );
        }
    }

    /* -------------------------------------------------------------------------
     *  ACCOUNT OUTSTANDING NOTICE (Summary)
     * ------------------------------------------------------------------------- */
    static public function send_outstanding_payment_notice( $account_id, $orders ) {
        if ( empty( $orders ) ) return;

        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_name   = get_bloginfo( 'name' );

        $account   = ( new Accounts )->get( $account_id );
        $plan      = json_decode( $account->plan );
        $customer  = new \WC_Customer( $plan->billing_user_id );
        $address   = $customer->get_billing();
        $email     = $address["email"];
        
        if ( empty( $email ) ) {
            $user  = get_user_by( 'id', $plan->billing_user_id );
            $email = $user->user_email;
        }
        if ( ! empty( $plan->additional_emails ) ) {
            $email .= ", {$plan->additional_emails}";
        }

        // Fetch Sites for this account
        $sites = ( new Account( $account_id ) )->sites();
        $site_list_html = "";
        
        if ( ! empty( $sites ) ) {
            $site_list_html = "<div style='background-color: #F5F7FA; border: 1px solid #E3E7EE; border-radius: 6px; padding: 15px; margin-bottom: 25px;'>
                <h4 style='margin: 0 0 10px; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Active Sites</h4>
                <ul style='margin: 0; padding-left: 20px; color: #565C66; font-size: 14px;'>";
            
            foreach ( $sites as $s ) {
                $site_list_html .= "<li style='margin-bottom: 4px;'>{$s['name']}</li>";
            }
            $site_list_html .= "</ul></div>";
        }

        // Build Invoice List
        $order_list_html = "";
        foreach ( $orders as $order ) {
            $pay_link = captaincore_get_checkout_payment_url( $order->get_checkout_payment_url() );
            $total    = $order->get_formatted_order_total();
            $date     = $order->get_date_created()->date('F j, Y');

            $order_list_html .= "
            <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 15px;'>
                <table width='100%'>
                    <tr>
                        <td style='vertical-align: middle; text-align: left;'>
                            <div style='font-weight: 700; color: #15181D; font-size: 16px;'>Order #{$order->get_id()}</div>
                            <div style='color: #666D7A; font-size: 14px;'>{$date}</div>
                        </td>
                        <td style='vertical-align: middle; text-align: right;'>
                            <div style='font-weight: 700; color: {$brand_color}; font-size: 16px; margin-bottom: 8px;'>{$total}</div>
                            <a href='{$pay_link}' style='font-size: 14px; font-weight: 600; color: {$brand_color}; text-decoration: none;'>Pay Now &rarr;</a>
                        </td>
                    </tr>
                </table>
            </div>";
        }

        $billing_html = self::get_billing_address_html( $orders[0] );

        $intro_text = "<p style='margin-bottom: 25px; line-height: 1.6;'>There are outstanding payments relating to your hosting plan with {$site_name} for account <strong>{$account->name}</strong>. To keep hosting services active, please pay the outstanding invoice(s) below.</p>";

        self::send_email_with_layout( 
            $email, 
            "Action Required: Outstanding Invoices", 
            "Payment Overdue", 
            $account->name, 
            $intro_text . $site_list_html . $order_list_html . $billing_html
        );
    }

    /* -------------------------------------------------------------------------
     *  CUSTOMER RECEIPT (Order Completed)
     * ------------------------------------------------------------------------- */
    static public function send_customer_receipt( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $admin_email = get_option( 'admin_email' );

        // Add Admin as BCC
        $headers = [ "Bcc: $admin_email" ];

        $total   = $order->get_formatted_order_total();
        $date    = $order->get_date_created()->date( 'F j, Y' );
        $billing = $order->get_address( 'billing' );
        $email   = $billing['email'];

        if ( empty( $email ) ) {
             $user  = get_user_by( 'id', $order->get_customer_id() );
             $email = $user->user_email;
        }

        $account_id = $order->get_meta( 'captaincore_account_id' );
        if ( $account_id ) {
            $account = ( new Accounts )->get( $account_id );
            if ( $account ) {
                $plan = json_decode( $account->plan );
                if ( ! empty( $plan->additional_emails ) ) {
                    $email .= ", {$plan->additional_emails}";
                }
            }
        }

        $items_html   = self::get_line_items_html( $order, $brand_color );
        $billing_html = self::get_billing_address_html( $order );

        $intro_html = "
            <div style='text-align: center; margin-bottom: 20px;'>
                <div style='display: inline-block; background-color: #E2F0E9; color: #166B42; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                    Paid in Full
                </div>
            </div>
            <div style='text-align: center; margin-bottom: 40px;'>
                <div style='font-family: \"JetBrains Mono\", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; margin-bottom: 10px; font-size: 36px; font-weight: 700; color: {$brand_color};'>{$total}</div>
                <div style='color: #666D7A; font-size: 14px;'>Thank you for your business.</div>
            </div>
        ";

        self::send_email_with_layout( 
            $email, 
            "Receipt for Order #{$order_id}", 
            "Receipt #{$order_id}", 
            $date, 
            $intro_html . $items_html . $billing_html,
            $headers
        );
    }
    
    /* -------------------------------------------------------------------------
     *  NEW USER NOTIFICATION
     * ------------------------------------------------------------------------- */
    static public function notify_new_user( $user_id = "" ) {
        $user = get_userdata( $user_id );
        if ( ! $user ) return false;

        // 1. Prepare Data
        $config        = Configurations::get();
        $brand_color   = $config->colors->primary ?? '#123E8C';
        $site_name     = get_bloginfo( 'name' ); // e.g., "Anchor Hosting"
        $admin_email   = get_option( 'admin_email' );
        
        // Handle First Name or fallback to Login
        $first_name = ! empty( $user->first_name ) ? $user->first_name : $user->user_login;

        // 2. Generate One-time Password Set-up Link
        $key = get_password_reset_key( $user );
        if ( is_wp_error( $key ) ) {
            return $key;
        }
        $action_link = network_site_url( "wp-login.php?action=rp&key=$key&login=" . rawurlencode( $user->user_login ), 'login' );

        // 3. Construct Body HTML
        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p>Welcome to {$site_name}. With the following, you can sign into your {$site_name} account in order to manage WordPress hosting services. Let me know at <a href='mailto:{$admin_email}' style='color: {$brand_color}; text-decoration: none;'>{$admin_email}</a> if you have any questions.</p>
                
                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin: 25px 0; text-align: center;'>
                    <p style='margin-bottom: 5px; font-size: 14px; color: #666D7A; text-transform: uppercase; letter-spacing: 0.05em;'>Your Login</p>
                    <div style='font-size: 20px; font-weight: 700; color: #15181D; margin-bottom: 20px;'>{$user->user_login}</div>
                    
                    <table role='presentation' border='0' cellpadding='0' cellspacing='0' style='margin: 0 auto;'>
                        <tr>
                            <td style='border-radius: 10px; background-color: {$brand_color};'>
                                <a href='{$action_link}' target='_blank' style='border: 1px solid {$brand_color}; border-radius: 10px; color: #ffffff; display: inline-block; font-size: 16px; font-weight: 600; padding: 12px 30px; text-decoration: none;'>One time set-up password link &rarr;</a>
                            </td>
                        </tr>
                    </table>
                </div>

                <p style='margin-top: 30px;'>
                    Austin Ginder
                </p>
            </div>
        ";

        // 4. Send using the established layout
        self::send_email_with_layout( 
            $user->user_email, 
            "Welcome to {$site_name}", 
            "Hey {$first_name},", 
            "Account Created", 
            $content_html 
        );

        return true;
    }

    /* -------------------------------------------------------------------------
     *  PASSWORD RESET NOTIFICATION
     * ------------------------------------------------------------------------- */
    static public function send_password_reset( $user, $key ) {
        if ( ! $user ) return;

        // 1. Prepare Data
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_name   = get_bloginfo( 'name' );
        $login       = $user->user_login;

        // 2. Generate Reset Link (Points to wp-login.php?action=rp)
        $reset_link = network_site_url( "wp-login.php?action=rp&key=$key&login=" . rawurlencode( $login ), 'login' );

        // 3. Construct Body HTML
        $content_html = "
            <div style='text-align: center; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p>Someone has requested a password reset for the following account:</p>
                
                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 15px; margin: 20px 0; display: inline-block;'>
                    <strong style='color: #15181D;'>{$login}</strong>
                </div>

                <p>If this was a mistake, just ignore this email and nothing will happen.</p>
                <p>To reset your password, click the button below:</p>

                <table role='presentation' border='0' cellpadding='0' cellspacing='0' style='margin: 30px auto;'>
                    <tr>
                        <td style='border-radius: 10px; background-color: {$brand_color};'>
                            <a href='{$reset_link}' target='_blank' style='border: 1px solid {$brand_color}; border-radius: 10px; color: #ffffff; display: inline-block; font-size: 16px; font-weight: 600; padding: 12px 30px; text-decoration: none;'>Reset Password &rarr;</a>
                        </td>
                    </tr>
                </table>
            </div>
        ";

        // 4. Send email
        self::send_email_with_layout(
            $user->user_email,
            "Password Reset Request",
            "Reset Password",
            $site_name,
            $content_html
        );
    }

    /* -------------------------------------------------------------------------
     *  AI RELAY SIGNUP
     * ------------------------------------------------------------------------- */

    /**
     * Signup link for a new AI Relay account. The link is single use and
     * expires in an hour (AiRelay::SIGNUP_TTL).
     */
    static public function send_ai_relay_signup( $email, $url ) {
        self::send_ai_relay_button_email(
            $email,
            "Finish creating your account",
            "Finish creating your account",
            "Someone (hopefully you) asked to create an account for AI Relay with this email address. Choose a password to finish. The link works once and expires in an hour.",
            $url,
            "Choose a password &rarr;",
            "If you did not ask for this, ignore this email and no account will be created."
        );
    }

    /**
     * Sent instead of a signup link when the email already has an account, so
     * the signup form answers the same way for known and unknown emails.
     */
    static public function send_ai_relay_existing_account( $email, $login_url ) {
        self::send_ai_relay_button_email(
            $email,
            "You already have an account",
            "You already have an account",
            "Someone (hopefully you) tried to create an account for AI Relay with this email address, but it already has one. Sign in to continue.",
            $login_url,
            "Sign in &rarr;",
            "Forgot your password? Use the reset link on the sign in page."
        );
    }

    /**
     * Where a project lives in the dashboard.
     */
    private static function ai_relay_project_url( $project ) {
        $config = Configurations::get();
        $path   = '/' . trim( (string) ( $config->path ?? '/account/' ), '/' ) . '/';
        return home_url( $path . 'ai-relay/' . (int) $project->ai_relay_project_id );
    }

    /**
     * To staff: a new project, a new customer message, or a paid launch.
     */
    static public function send_ai_relay_staff_notice( $project, $message = null, $is_new = false, $event = '' ) {
        $owner = get_userdata( $project->user_id );
        $who   = $owner ? $owner->display_name . ' <' . $owner->user_email . '>' : 'A customer';
        if ( $event === 'launched' && AiRelay::is_free( $project ) ) {
            $subject = "AI Relay launched: {$project->name}";
            $intro   = "{$who} approved {$project->name} for launch. It is an existing site on their own account, so nothing was charged. Take it live.";
        } elseif ( $event === 'launched' ) {
            $subject = "AI Relay launched: {$project->name}";
            $intro   = "{$who} launched {$project->name}. The first year was charged and the site is on their account now.";
        } elseif ( $is_new ) {
            $subject = "New AI Relay build: {$project->name}";
            $intro   = "{$who} started an AI Relay build.";
        } else {
            $subject = "AI Relay message: {$project->name}";
            $intro   = "{$who} added to the AI Relay thread.";
        }
        $body = $message ? self::ai_relay_message_html( $message ) : '';
        self::send_ai_relay_button_email( get_option( 'admin_email' ), $subject, $subject, $intro, self::ai_relay_project_url( $project ), "Open the project &rarr;", "Reply from the project page in CaptainCore.", $body );
    }

    /**
     * To staff: a new AI Relay request, or a customer's reply on one. Relay
     * runs on a day's turnaround, so this email (not a phone push) is the
     * nudge, and the daily pass works the AI Relay queue.
     */
    static public function send_relay_staff_notice( $conversation, $message, $is_new = false ) {
        if ( ! $conversation ) {
            return;
        }
        $who     = trim( (string) $conversation->contact_name ) !== '' ? $conversation->contact_name . ' <' . $conversation->contact_email . '>' : 'A customer';
        $site    = ! empty( $conversation->site_id ) ? Sites::get( (int) $conversation->site_id ) : null;
        $subject = ( $is_new ? 'New AI Relay request: ' : 'AI Relay reply: ' ) . $conversation->subject;
        $intro   = $is_new ? "{$who} opened an AI Relay request" . ( $site ? " for {$site->name}." : '.' ) : "{$who} replied on an AI Relay request" . ( $site ? " for {$site->name}." : '.' );
        $body    = trim( (string) ( $message['body'] ?? '' ) );
        $html    = $body !== '' ? "<div style='margin: 20px 0 0; padding: 15px 15px 3px; background: #F5F7FA; border-radius: 6px; text-align: left; color: #15181D;'>" . strtr( Chat::markdown_html( $body ), [ '<p>' => "<p style='margin: 0 0 12px;'>" ] ) . '</div>' : '';
        $files   = count( (array) ( $message['attachments'] ?? [] ) );
        if ( $files ) {
            $html .= "<p style='margin: 12px 0 0; font-size: 14px; color: #666D7A; text-align: left;'>{$files} file(s) attached.</p>";
        }
        self::send_ai_relay_button_email( get_option( 'admin_email' ), $subject, $subject, $intro, home_url( '/account/ai-relay/' . (int) $conversation->chat_conversation_id ), 'Open the request &rarr;', 'Reply from AI Relay in CaptainCore.', $html );
    }

    /**
     * To the customer: staff replied in the thread.
     */
    static public function send_ai_relay_customer_notice( $project, $message ) {
        $owner = get_userdata( $project->user_id );
        if ( ! $owner ) {
            return;
        }
        self::send_ai_relay_button_email(
            $owner->user_email,
            "New message about {$project->name}",
            "New message about your site",
            "There is a new message about {$project->name}.",
            self::ai_relay_project_url( $project ),
            "Read and reply &rarr;",
            "You can reply and add files from the project page.",
            self::ai_relay_message_html( $message )
        );
    }

    /**
     * To the customer: their site exists. Links the site and, when given, the
     * one-time set-password link for their editor account on it.
     */
    static public function send_ai_relay_site_ready( $project, $login_url = '' ) {
        $owner = get_userdata( $project->user_id );
        if ( ! $owner ) {
            return;
        }
        self::send_ai_relay_button_email(
            $owner->user_email,
            "Your site is up: {$project->name}",
            "Your site is up",
            "Work has started on {$project->name}. You can watch it come together at the link below while we build. Send changes, files or questions from your project page.",
            self::ai_relay_project_url( $project ),
            "Open your project &rarr;",
            self::ai_relay_charge_note( $project ),
            self::ai_relay_site_links_html( $project, $login_url )
        );
    }

    /**
     * To the customer: the preview is ready and Launch is available.
     */
    static public function send_ai_relay_preview_ready( $project, $login_url = '' ) {
        $owner = get_userdata( $project->user_id );
        if ( ! $owner ) {
            return;
        }
        self::send_ai_relay_button_email(
            $owner->user_email,
            "Ready to launch: {$project->name}",
            "Your site is ready to launch",
            "Take a look at {$project->name}. Ask for changes in the thread, or launch it when you are happy. " . ( AiRelay::is_free( $project ) ? 'There is no charge: the site is already part of your hosting.' : 'Launching commits to one year of hosting at $240.' ),
            self::ai_relay_project_url( $project ),
            "Review and launch &rarr;",
            self::ai_relay_charge_note( $project ),
            self::ai_relay_site_links_html( $project, $login_url )
        );
    }

    /**
     * Footnote on customer emails. Existing-site builds are never charged.
     */
    private static function ai_relay_charge_note( $project ) {
        return AiRelay::is_free( $project ) ? 'There is no charge for this build.' : 'Nothing is charged until you press Launch.';
    }

    private static function ai_relay_site_links_html( $project, $login_url ) {
        $html = '';
        if ( ! empty( $project->preview_url ) ) {
            $url   = esc_url( $project->preview_url );
            $html .= "<p style='margin: 20px 0 0; padding: 15px; background: #F5F7FA; border-radius: 6px; text-align: left; color: #15181D;'>Your site: <a href='{$url}' style='color: #123E8C; font-weight: 600;'>" . esc_html( preg_replace( '#^https?://#', '', untrailingslashit( $project->preview_url ) ) ) . "</a>";
            if ( $login_url !== '' ) {
                $html .= "<br>You are an editor on it. <a href='" . esc_url( $login_url ) . "' style='color: #123E8C; font-weight: 600;'>Choose your password</a> to log in. That link works once and expires in 24 hours; after that use Lost your password on the login page.";
            }
            $html .= "</p>";
        }
        return $html;
    }

    private static function ai_relay_message_html( $message ) {
        $files = (array) json_decode( (string) $message->files, true );
        $html  = '';
        if ( trim( (string) $message->body ) !== '' ) {
            // Email clients ignore stylesheets, so the rendered Markdown's
            // block tags get their spacing inline.
            $body = strtr( AiRelay::body_html( $message->body ), [
                '<p>'  => "<p style='margin: 0 0 12px;'>",
                '<ul>' => "<ul style='margin: 0 0 12px; padding-left: 22px;'>",
                '<ol>' => "<ol style='margin: 0 0 12px; padding-left: 22px;'>",
                '<li>' => "<li style='margin: 0 0 6px;'>",
            ] );
            $html .= "<div style='margin: 20px 0 0; padding: 15px 15px 3px; background: #F5F7FA; border-radius: 6px; text-align: left; color: #15181D;'>{$body}</div>";
        }
        if ( $files ) {
            $html .= "<p style='margin: 12px 0 0; font-size: 14px; color: #666D7A; text-align: left;'>" . count( $files ) . " file(s) attached: " . esc_html( implode( ', ', array_column( $files, 'name' ) ) ) . "</p>";
        }
        return $html;
    }

    private static function send_ai_relay_button_email( $email, $subject, $headline, $intro, $url, $label, $footnote, $extra_html = '' ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $url         = esc_url( $url );

        $content_html = "
            <div style='text-align: center; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p>" . esc_html( $intro ) . "</p>
                {$extra_html}
                <table role='presentation' border='0' cellpadding='0' cellspacing='0' style='margin: 30px auto;'>
                    <tr>
                        <td style='border-radius: 10px; background-color: {$brand_color};'>
                            <a href='{$url}' target='_blank' style='border: 1px solid {$brand_color}; border-radius: 10px; color: #ffffff; display: inline-block; font-size: 16px; font-weight: 600; padding: 12px 30px; text-decoration: none;'>{$label}</a>
                        </td>
                    </tr>
                </table>
                <p style='font-size: 14px; color: #A3ACB9;'>" . esc_html( $footnote ) . "</p>
            </div>
        ";

        self::send_email_with_layout( $email, $subject, $headline, get_bloginfo( 'name' ), $content_html );
    }

    /* -------------------------------------------------------------------------
     *  NEW LOCATION LOGIN VERIFICATION
     * ------------------------------------------------------------------------- */
    static public function send_login_verification( $user, $verify_url, $fingerprint ) {
        if ( ! $user ) return;

        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_name   = get_bloginfo( 'name' );
        $login       = $user->user_login;

        $country = ! empty( $fingerprint['country'] ) ? $fingerprint['country'] : 'Unknown location';
        $ip      = ! empty( $fingerprint['ip'] )      ? $fingerprint['ip']      : 'Unknown IP';
        $asn     = ! empty( $fingerprint['asn'] )     ? 'AS' . (int) $fingerprint['asn']  : '';
        $ua_raw  = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
        $ua      = esc_html( mb_strimwidth( $ua_raw, 0, 140, '…' ) );

        $location_line = esc_html( $country );
        if ( $asn ) {
            $location_line .= ' · ' . esc_html( $asn );
        }

        $content_html = "
            <div style='text-align: center; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p>A sign-in from a new location was just attempted for your account:</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin: 20px 0; display: inline-block; text-align: left; min-width: 280px;'>
                    <div style='margin-bottom: 10px;'><strong style='color: #15181D;'>" . esc_html( $login ) . "</strong></div>
                    <div style='font-size: 13px; color: #666D7A;'>Location: <strong style='color: #565C66;'>{$location_line}</strong></div>
                    <div style='font-size: 13px; color: #666D7A;'>IP: <strong style='color: #565C66;'>" . esc_html( $ip ) . "</strong></div>
                    <div style='font-size: 12px; color: #A3ACB9; margin-top: 8px;'>{$ua}</div>
                </div>

                <p>If this was you, click the button below to finish signing in. The link expires in 30&nbsp;minutes.</p>

                <table role='presentation' border='0' cellpadding='0' cellspacing='0' style='margin: 30px auto;'>
                    <tr>
                        <td style='border-radius: 10px; background-color: {$brand_color};'>
                            <a href='" . esc_url( $verify_url ) . "' target='_blank' style='border: 1px solid {$brand_color}; border-radius: 10px; color: #ffffff; display: inline-block; font-size: 16px; font-weight: 600; padding: 12px 30px; text-decoration: none;'>Confirm sign-in &rarr;</a>
                        </td>
                    </tr>
                </table>

                <p style='font-size: 13px; color: #666D7A;'>If this was not you, ignore this email and change your password — someone may have your credentials.</p>
            </div>
        ";

        self::send_email_with_layout(
            $user->user_email,
            "Confirm new sign-in to {$site_name}",
            "New location sign-in",
            $site_name,
            $content_html
        );
    }

    /* -------------------------------------------------------------------------
     *  ACCESS GRANTED NOTIFICATION (Existing User)
     * ------------------------------------------------------------------------- */
    static public function send_access_granted_notification( $to_email, $account_name, $sites = [], $domains = [] ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $login_url   = home_url() . ( $config->path ?? '/account/' );

        // 1. Build Site List Preview
        $site_list_html = "";
        if ( ! empty( $sites ) ) {
            $site_list_html = "<div style='background-color: #F5F7FA; border: 1px solid #E3E7EE; border-radius: 6px; padding: 15px; margin-top: 20px; text-align: left;'>
                <h4 style='margin: 0 0 10px; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Included Sites</h4>
                <ul style='margin: 0; padding-left: 20px; color: #565C66; font-size: 14px;'>";
            
            $count = 0;
            foreach ( $sites as $s ) {
                if ( $count >= 5 ) {
                    $remaining = count( $sites ) - 5;
                    $site_list_html .= "<li style='margin-bottom: 4px; font-style: italic; color: #666D7A;'>...and $remaining more.</li>";
                    break;
                }
                // Handle array format from Account::sites()
                $name = is_array($s) ? $s['name'] : $s->name;
                $site_list_html .= "<li style='margin-bottom: 4px;'>{$name}</li>";
                $count++;
            }
            $site_list_html .= "</ul></div>";
        }

        $domain_text = "";
        $domain_count = count($domains);
        if ( $domain_count > 0 ) {
            $domain_text = " and {$domain_count} domain" . ($domain_count !== 1 ? 's' : '');
        }

        $intro_text = "<p style='margin-bottom: 25px; line-height: 1.6;'>You have been granted access to the account <strong>{$account_name}</strong>.</p>";
        $intro_text .= "<p style='margin-bottom: 0; line-height: 1.6;'>This includes access to " . count($sites) . " website(s){$domain_text}.</p>";

        $action_button = "
            <div style='text-align: center; margin: 35px 0;'>
                <table role='presentation' border='0' cellpadding='0' cellspacing='0' style='margin: 0 auto;'>
                    <tr>
                        <td style='border-radius: 10px; background-color: {$brand_color};'>
                            <a href='{$login_url}' target='_blank' style='border: 1px solid {$brand_color}; border-radius: 10px; color: #ffffff; display: inline-block; font-size: 16px; font-weight: 600; padding: 12px 30px; text-decoration: none;'>Log in to Dashboard &rarr;</a>
                        </td>
                    </tr>
                </table>
            </div>
        ";

        self::send_email_with_layout( 
            $to_email, 
            "Access granted to {$account_name}", 
            "Access Granted", 
            $account_name, 
            $intro_text . $site_list_html . $action_button
        );
    }

    /* -------------------------------------------------------------------------
     *  NEW USER INVITE (Account Creation)
     * ------------------------------------------------------------------------- */
    static public function send_invite_new_user( $to_email, $account_name, $invite_url ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_name   = get_bloginfo( 'name' );

        $intro_text = "<p style='margin-bottom: 25px; line-height: 1.6;'>You have been granted access to the account <strong>{$account_name}</strong>.</p>";
        $intro_text .= "<p style='margin-bottom: 0; line-height: 1.6;'>Please click the button below to accept the invitation and set up your login.</p>";

        $action_button = "
            <div style='text-align: center; margin: 35px 0;'>
                <table role='presentation' border='0' cellpadding='0' cellspacing='0' style='margin: 0 auto;'>
                    <tr>
                        <td style='border-radius: 10px; background-color: {$brand_color};'>
                            <a href='{$invite_url}' target='_blank' style='border: 1px solid {$brand_color}; border-radius: 10px; color: #ffffff; display: inline-block; font-size: 16px; font-weight: 600; padding: 12px 30px; text-decoration: none;'>Accept Invitation &rarr;</a>
                        </td>
                    </tr>
                </table>
            </div>
            <p style='text-align: center; font-size: 12px; color: #A3ACB9;'>If the button doesn't work, copy and paste this link:<br><a href='{$invite_url}' style='color: {$brand_color};'>{$invite_url}</a></p>
        ";

        self::send_email_with_layout( 
            $to_email, 
            "Hosting account invite: {$account_name}", 
            "You're Invited", 
            "to {$site_name}", 
            $intro_text . $action_button
        );
    }

    /* -------------------------------------------------------------------------
     *  SNAPSHOT READY
     * ------------------------------------------------------------------------- */
    static public function send_snapshot_ready( $to_email, $site_name, $snapshot_id, $download_url ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';

        $intro_text = "<p style='margin-bottom: 25px; line-height: 1.6;'>The snapshot you requested for <strong>{$site_name}</strong> is ready.</p>";
        $intro_text .= "<div style='background-color: #F5F7FA; padding: 15px; border-radius: 6px; border: 1px solid #E3E7EE; margin-bottom: 25px; text-align: center;'><strong>Snapshot #{$snapshot_id}</strong><br><small style='color: #666D7A;'>Link expires in 7 days.</small></div>";

        $action_button = "
            <div style='text-align: center; margin: 35px 0;'>
                <table role='presentation' border='0' cellpadding='0' cellspacing='0' style='margin: 0 auto;'>
                    <tr>
                        <td style='border-radius: 10px; background-color: {$brand_color};'>
                            <a href='{$download_url}' target='_blank' style='border: 1px solid {$brand_color}; border-radius: 10px; color: #ffffff; display: inline-block; font-size: 16px; font-weight: 600; padding: 12px 30px; text-decoration: none;'>Download Snapshot &rarr;</a>
                        </td>
                    </tr>
                </table>
            </div>
        ";

        self::send_email_with_layout( 
            $to_email, 
            "Snapshot #{$snapshot_id} Ready", 
            "Snapshot Ready", 
            $site_name, 
            $intro_text . $action_button
        );
    }

    /* -------------------------------------------------------------------------
     *  BACKUP DOWNLOAD READY
     * ------------------------------------------------------------------------- */
    static public function send_backup_download_ready( $to_email, $site_name, $environment, $file_count, $timestamp, $download_url ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';

        $intro_text = "<p style='margin-bottom: 25px; line-height: 1.6;'>Contains <strong>{$file_count}</strong> files from <strong>{$site_name}</strong> {$environment} environment as of {$timestamp}.</p>";
        $intro_text .= "<div style='background-color: #F5F7FA; padding: 15px; border-radius: 6px; border: 1px solid #E3E7EE; margin-bottom: 25px; text-align: center;'><small style='color: #666D7A;'>Link expires in 7 days.</small></div>";

        $action_button = "
            <div style='text-align: center; margin: 35px 0;'>
                <table role='presentation' border='0' cellpadding='0' cellspacing='0' style='margin: 0 auto;'>
                    <tr>
                        <td style='border-radius: 10px; background-color: {$brand_color};'>
                            <a href='{$download_url}' target='_blank' style='border: 1px solid {$brand_color}; border-radius: 10px; color: #ffffff; display: inline-block; font-size: 16px; font-weight: 600; padding: 12px 30px; text-decoration: none;'>Download Backup &rarr;</a>
                        </td>
                    </tr>
                </table>
            </div>
        ";

        self::send_email_with_layout(
            $to_email,
            "Backup Download Ready: {$site_name}",
            "Backup Download Ready",
            $site_name,
            $intro_text . $action_button
        );
    }

    /* -------------------------------------------------------------------------
     *  MONITOR ALERT
     * ------------------------------------------------------------------------- */
    static public function send_monitor_alert( $to_email, $subject, $content_html ) {
        self::send_email_with_layout( $to_email, $subject, "Monitor Alert", $subject, $content_html );
    }

    /* -------------------------------------------------------------------------
     *  GENERIC PROCESS NOTIFICATION (Copy/Deploy)
     * ------------------------------------------------------------------------- */
    static public function send_process_completed( $to_email, $subject, $headline, $subheadline, $message, $link_url = '' ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';

        $content = "<p style='margin-bottom: 25px; line-height: 1.6;'>{$message}</p>";

        if ( ! empty( $link_url ) ) {
            $content .= "
                <div style='text-align: center; margin: 35px 0;'>
                    <table role='presentation' border='0' cellpadding='0' cellspacing='0' style='margin: 0 auto;'>
                        <tr>
                            <td style='border-radius: 10px; background-color: {$brand_color};'>
                                <a href='{$link_url}' target='_blank' style='border: 1px solid {$brand_color}; border-radius: 10px; color: #ffffff; display: inline-block; font-size: 16px; font-weight: 600; padding: 12px 30px; text-decoration: none;'>View Site &rarr;</a>
                            </td>
                        </tr>
                    </table>
                </div>
                <p style='text-align: center; font-size: 12px; color: #A3ACB9;'><a href='{$link_url}' style='color: {$brand_color};'>{$link_url}</a></p>
            ";
        }

        self::send_email_with_layout( $to_email, $subject, $headline, $subheadline, $content );
    }

    /* -------------------------------------------------------------------------
     *  SITE REMOVAL REQUEST (Admin Notify)
     * ------------------------------------------------------------------------- */
    static public function send_site_removal_request( $site, $user, $is_removal ) {
        // Escaped for the HTML body. These are customer-set (display_name) or
        // caller-supplied (plan fields), and every sibling cell here is already
        // escaped - the omission was inconsistent, not deliberate.
        $user_name_html = esc_html( $user->name ?? "" );
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_name   = get_bloginfo( 'name' );
        $admin_email = get_option( 'admin_email' );

        // Determine content based on action (Remove vs Cancel)
        if ( $is_removal ) {
            $subject     = "{$site_name} - Site Removal Request";
            $headline    = "Removal Requested";
            $subheadline = $site->name;
            $intro_text  = "A request has been submitted to remove the following site.";
            $status_color = "#BF3B2E"; // Red
            $status_text  = "Removal Pending";
        } else {
            $subject     = "{$site_name} - Cancel Site Removal Request";
            $headline    = "Removal Cancelled";
            $subheadline = $site->name;
            $intro_text  = "A request has been submitted to keep this site. Please disregard the previous removal request.";
            $status_color = "#1C8A55"; // Green
            $status_text  = "Active";
        }

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p style='margin-bottom: 25px;'>{$intro_text}</p>
                
                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site Name</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $site->name ) . "</td>
                        </tr>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site ID</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>#{$site->site_id}</td>
                        </tr>
                        <tr>
                            <td style='padding-top: 10px; border-top: 1px solid #E3E7EE; color: #666D7A; font-size: 14px;'>Requested By</td>
                            <td style='padding-top: 10px; border-top: 1px solid #E3E7EE; color: #15181D; font-weight: 600; text-align: right;'>
                                {$user_name_html} <span style='color: #A3ACB9; font-weight: 400;'>(#{$user->user_id})</span>
                            </td>
                        </tr>
                    </table>
                </div>

                <div style='text-align: center;'>
                    <div style='display: inline-block; background-color: {$status_color}; color: #ffffff; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        {$status_text}
                    </div>
                </div>
            </div>
        ";

        // Reply to the user requesting the action
        $reply_to = ! empty( $user->name ) ? "{$user->name} <{$user->email}>" : $user->email;
        $headers = [ "Reply-To: $reply_to" ];

        self::send_email_with_layout(
            $admin_email,
            $subject,
            $headline,
            $subheadline,
            $content_html,
            $headers
        );
    }

    /* -------------------------------------------------------------------------
     *  MYKINSTA REMOVAL REQUEST (Admin Notify)
     * ------------------------------------------------------------------------- */
    static public function send_kinsta_removal_request( $site, $email, $user ) {
        $rows = '';
        foreach ( [ 'Remove' => $email, 'Site' => $site->name . " (#{$site->site_id})", 'Requested by' => ( $user->name ?? '' ) . ' (#' . ( $user->user_id ?? 0 ) . ')' ] as $label => $value ) {
            $rows .= "<tr><td style='padding: 5px 0; color: #666D7A; font-size: 14px;'>" . esc_html( $label ) . "</td><td style='padding: 5px 0; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $value ) . '</td></tr>';
        }
        $url     = esc_url( "https://my.kinsta.com/sites/details/{$site->provider_site_id}" );
        $content = "<div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
            <p style='margin-bottom: 25px;'>Kinsta's API cannot remove people, so this one is done in MyKinsta: open the site, then User management.</p>
            <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'><table width='100%' cellpadding='0' cellspacing='0'>{$rows}</table></div>
            <p><a href='{$url}'>Open the site in MyKinsta</a></p>
        </div>";
        $headers = empty( $user->email ) ? [] : [ 'Reply-To: ' . ( empty( $user->name ) ? $user->email : "{$user->name} <{$user->email}>" ) ];
        self::send_email_with_layout( get_option( 'admin_email' ), get_bloginfo( 'name' ) . ' - MyKinsta Removal Request', 'MyKinsta Removal Requested', $site->name, $content, $headers );
    }

    /* -------------------------------------------------------------------------
     *  SITE AUDIT REQUEST (Admin Notify)
     * ------------------------------------------------------------------------- */
    static public function send_site_audit_request( $site, $environment, $user, $report_type, $notes, $is_request ) {
        // Escaped for the HTML body. These are customer-set (display_name) or
        // caller-supplied (plan fields), and every sibling cell here is already
        // escaped - the omission was inconsistent, not deliberate.
        $user_name_html = esc_html( $user->name ?? "" );
        $site_name   = get_bloginfo( 'name' );
        $admin_email = get_option( 'admin_email' );

        $report_type_map = [
            'security_audit'     => 'Security Audit',
            'malware_incident'   => 'Malware Incident Report',
            'performance_review' => 'Performance Review',
            'accessibility_audit' => 'Accessibility Audit',
            'debug_report'       => 'Debug Report',
            'incident_report'    => 'Incident Report',
        ];
        $report_type_label = $report_type_map[ $report_type ] ?? ucwords( str_replace( '_', ' ', $report_type ) );
        $environment_name  = $environment->environment ?? '';

        if ( $is_request ) {
            $subject      = "{$site_name} - Site Audit Request";
            $headline     = "Audit Requested";
            $subheadline  = $site->name;
            $intro_text   = "A request has been submitted for a site audit.";
            $status_color = "#C05C24"; // Orange
            $status_text  = "Audit Pending";
        } else {
            $subject      = "{$site_name} - Cancel Site Audit Request";
            $headline     = "Audit Cancelled";
            $subheadline  = $site->name;
            $intro_text   = "The audit request has been cancelled. Please disregard the previous request.";
            $status_color = "#1C8A55"; // Green
            $status_text  = "Cancelled";
        }

        $notes_html = '';
        if ( ! empty( $notes ) ) {
            $notes_escaped = nl2br( esc_html( $notes ) );
            $notes_html = "
                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <div style='color: #666D7A; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 8px;'>Notes from Customer</div>
                    <div style='color: #15181D; font-size: 14px; line-height: 1.6;'>{$notes_escaped}</div>
                </div>
            ";
        }

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p style='margin-bottom: 25px;'>{$intro_text}</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site Name</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $site->name ) . "</td>
                        </tr>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site ID</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>#{$site->site_id}</td>
                        </tr>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Environment</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>{$environment_name}</td>
                        </tr>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Report Type</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>{$report_type_label}</td>
                        </tr>
                        <tr>
                            <td style='padding-top: 10px; border-top: 1px solid #E3E7EE; color: #666D7A; font-size: 14px;'>Requested By</td>
                            <td style='padding-top: 10px; border-top: 1px solid #E3E7EE; color: #15181D; font-weight: 600; text-align: right;'>
                                {$user_name_html} <span style='color: #A3ACB9; font-weight: 400;'>(#{$user->user_id})</span>
                            </td>
                        </tr>
                    </table>
                </div>

                {$notes_html}

                <div style='text-align: center;'>
                    <div style='display: inline-block; background-color: {$status_color}; color: #ffffff; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        {$status_text}
                    </div>
                </div>
            </div>
        ";

        $reply_to = ! empty( $user->name ) ? "{$user->name} <{$user->email}>" : $user->email;
        $headers  = [ "Reply-To: $reply_to" ];

        self::send_email_with_layout(
            $admin_email,
            $subject,
            $headline,
            $subheadline,
            $content_html,
            $headers
        );
    }

    /* -------------------------------------------------------------------------
     *  CANCEL PLAN REQUEST (Admin Notify)
     * ------------------------------------------------------------------------- */
    static public function send_cancel_plan_request( $subscription, $user ) {
        // Escaped for the HTML body. These are customer-set (display_name) or
        // caller-supplied (plan fields), and every sibling cell here is already
        // escaped - the omission was inconsistent, not deliberate.
        $user_name_html  = esc_html( $user["name"] ?? "" );
        $user_email_html = esc_html( $user["email"] ?? "" );
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_name   = get_bloginfo( 'name' );
        $admin_email = get_option( 'admin_email' );

        $subject     = "{$site_name} - Cancel Plan Request";
        $headline    = "Cancellation Requested";
        $subheadline = $subscription->name;

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p style='margin-bottom: 25px;'>A request has been submitted to cancel the following plan.</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Plan Name</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>{$subscription->name}</td>
                        </tr>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Account ID</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>#{$subscription->account_id}</td>
                        </tr>
                        <tr>
                            <td style='padding-top: 10px; border-top: 1px solid #E3E7EE; color: #666D7A; font-size: 14px;'>Requested By</td>
                            <td style='padding-top: 10px; border-top: 1px solid #E3E7EE; color: #15181D; font-weight: 600; text-align: right;'>
                                {$user_name_html} <span style='color: #A3ACB9; font-weight: 400;'>({$user_email_html})</span>
                            </td>
                        </tr>
                    </table>
                </div>

                <div style='text-align: center;'>
                    <div style='display: inline-block; background-color: #BF3B2E; color: #ffffff; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        Cancellation Pending
                    </div>
                </div>
            </div>
        ";

        // Reply to the user requesting the action
        $headers = [ "Reply-To: {$user['name']} <{$user['email']}>" ];

        self::send_email_with_layout(
            $admin_email,
            $subject,
            $headline,
            $subheadline,
            $content_html,
            $headers
        );
    }

    /* -------------------------------------------------------------------------
     *  PLAN CHANGE REQUEST (Admin Notify)
     * ------------------------------------------------------------------------- */
    static public function send_plan_change_request( $subscription, $user ) {
        // Escaped for the HTML body. These are customer-set (display_name) or
        // caller-supplied (plan fields), and every sibling cell here is already
        // escaped - the omission was inconsistent, not deliberate.
        $user_name_html      = esc_html( $user["name"] ?? "" );
        $user_email_html     = esc_html( $user["email"] ?? "" );
        $plan_name_html      = esc_html( $subscription->plan["name"] ?? "" );
        $plan_interval_html  = esc_html( $subscription->plan["interval"] ?? "" );
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_name   = get_bloginfo( 'name' );
        $admin_email = get_option( 'admin_email' );

        $subject     = "{$site_name} - Plan Change Request";
        $headline    = "Change Requested";
        $subheadline = $subscription->name;

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p style='margin-bottom: 25px;'>A request has been submitted to change the following plan.</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Current Plan</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>{$subscription->name}</td>
                        </tr>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>New Plan</td>
                            <td style='padding-bottom: 10px; color: {$brand_color}; font-weight: 600; text-align: right;'>{$plan_name_html}</td>
                        </tr>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>New Interval</td>
                            <td style='padding-bottom: 10px; color: {$brand_color}; font-weight: 600; text-align: right;'>{$plan_interval_html}</td>
                        </tr>
                        <tr>
                            <td style='padding-top: 10px; border-top: 1px solid #E3E7EE; color: #666D7A; font-size: 14px;'>Requested By</td>
                            <td style='padding-top: 10px; border-top: 1px solid #E3E7EE; color: #15181D; font-weight: 600; text-align: right;'>
                                {$user_name_html} <span style='color: #A3ACB9; font-weight: 400;'>({$user_email_html})</span>
                            </td>
                        </tr>
                    </table>
                </div>

                <div style='text-align: center;'>
                    <div style='display: inline-block; background-color: {$brand_color}; color: #ffffff; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        Change Pending
                    </div>
                </div>
            </div>
        ";

        // Reply to the user requesting the action
        $headers = [ "Reply-To: {$user['name']} <{$user['email']}>" ];

        self::send_email_with_layout(
            $admin_email,
            $subject,
            $headline,
            $subheadline,
            $content_html,
            $headers
        );
    }

    /* -------------------------------------------------------------------------
     *  NEW SITE REQUEST (Admin Notify)
     * ------------------------------------------------------------------------- */
    static public function send_site_request_notification( $site_name, $site_notes, $account_name, $user ) {
        // Escaped for the HTML body. These are customer-set (display_name) or
        // caller-supplied (plan fields), and every sibling cell here is already
        // escaped - the omission was inconsistent, not deliberate.
        $user_name_html = esc_html( $user->name ?? "" );
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $admin_email = get_option( 'admin_email' );

        $subject     = "New Site Request: {$site_name}";
        $headline    = "New Site Requested";
        $subheadline = $site_name;

        // Notes Section
        $notes_html = "";
        if ( ! empty( $site_notes ) ) {
            $notes_html = "
                <div style='margin-top: 25px; padding-top: 20px; border-top: 1px solid #E3E7EE;'>
                    <h4 style='margin: 0 0 10px; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Notes</h4>
                    <p style='margin: 0; font-style: italic; color: #565C66;'>\"" . nl2br( esc_html( wp_unslash( $site_notes ) ) ) . "\"</p>
                </div>
            ";
        }

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p style='margin-bottom: 25px;'>A new site request has been submitted.</p>
                
                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site Name</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $site_name ) . "</td>
                        </tr>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Account</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $account_name ) . "</td>
                        </tr>
                        <tr>
                            <td style='padding-top: 10px; border-top: 1px solid #E3E7EE; color: #666D7A; font-size: 14px;'>Requested By</td>
                            <td style='padding-top: 10px; border-top: 1px solid #E3E7EE; color: #15181D; font-weight: 600; text-align: right;'>
                                {$user_name_html} <span style='color: #A3ACB9; font-weight: 400;'>(#{$user->user_id})</span>
                            </td>
                        </tr>
                    </table>
                </div>
                {$notes_html}
            </div>
        ";

        // Reply to the user requesting the action
        if ( ! empty( $user->name ) ) {
            $headers = [ "Reply-To: {$user->name} <{$user->email}>" ];
        } else {
            $headers = [ "Reply-To: <{$user->email}>" ];
        }

        self::send_email_with_layout( 
            $admin_email, 
            $subject, 
            $headline, 
            $subheadline, 
            $content_html,
            $headers
        );
    }

    /**
     * Notes a customer left in the New site dialog, for the team. Sent once
     * the provider accepted the create, so it always names a real site.
     *
     * @param object $site    name, domain, datacenter, clone (source name or ''), start ('empty' for no WordPress).
     * @param string $notes   What they wrote (already trimmed and capped).
     * @param string $account The account the site was created in.
     * @param object $user    User::fetch() of the creator.
     */
    static public function send_new_site_notes( $site, $notes, $account, $user ) {
        $admin_email = get_option( 'admin_email' );
        $site        = (object) $site;
        $name        = (string) ( $site->name ?? '' );
        $row         = function ( $label, $value, $last = false ) {
            $pad = $last ? '' : 'padding-bottom: 10px;';
            return "<tr><td style='{$pad} color: #666D7A; font-size: 14px;'>" . esc_html( $label ) . "</td>"
                . "<td style='{$pad} color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $value ) . "</td></tr>";
        };
        $rows  = $row( 'Site name', $name );
        if ( ! empty( $site->domain ) && $site->domain !== $name ) {
            $rows .= $row( 'Domain', $site->domain );
        }
        $rows .= $row( 'Account', $account ?: 'New account' );
        $rows .= $row( 'Start', ! empty( $site->clone ) ? 'Copy of ' . $site->clone : ( ( $site->start ?? '' ) === 'empty' ? 'Empty site (no WordPress)' : 'Fresh WordPress' ) );
        if ( empty( $site->clone ) && ! empty( $site->datacenter ) ) {
            $rows .= $row( 'Datacenter', $site->datacenter );
        }
        $rows .= $row( 'Created by', trim( ( $user->name ?? '' ) . ' #' . ( $user->user_id ?? '' ) ), true );

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p style='margin-bottom: 20px;'>A new site was just created and its owner left a note for the team.</p>
                <div style='background-color: #F4F6F9; border-radius: 6px; padding: 16px 20px; margin-bottom: 20px;'>
                    <p style='margin: 0; color: #15181D;'>" . nl2br( esc_html( $notes ) ) . "</p>
                </div>
                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>{$rows}</table>
                </div>
            </div>
        ";

        // Reply goes to the person who wrote the note. Header values must not
        // carry line breaks or angle brackets from a customer-set display name.
        $headers = [];
        $email   = sanitize_email( $user->email ?? '' );
        if ( $email ) {
            $display   = trim( str_replace( [ "\r", "\n", '<', '>', '"' ], '', (string) ( $user->name ?? '' ) ) );
            $headers[] = $display ? "Reply-To: \"{$display}\" <{$email}>" : "Reply-To: <{$email}>";
        }

        self::send_email_with_layout(
            $admin_email,
            "New site notes: {$name}",
            'Notes on a new site',
            $name,
            $content_html,
            $headers
        );
    }

    /* -------------------------------------------------------------------------
     *  HELPER: Make Images Responsive for Email
     * ------------------------------------------------------------------------- */
    private static function make_images_responsive( $content ) {
        // Core image lightbox injects <button class="lightbox-trigger"> next to
        // captioned images. In email the expand SVG is white-on-white and the
        // button renders as an empty pill above the caption.
        $content = preg_replace( '/<button[^>]*class="[^"]*lightbox-trigger[^"]*"[^>]*>.*?<\/button>/is', '', $content );
        $content = preg_replace( '/<div[^>]*class="[^"]*wp-lightbox-overlay[^"]*"[^>]*>.*?<\/div>/is', '', $content );
        $content = preg_replace( '/\s+data-wp-[a-z0-9_-]+(?:=(?:"[^"]*"|\'[^\']*\'))?/i', '', $content );

        // Figure + caption as a simple card so the caption sits with the image.
        $content = preg_replace_callback(
            '/<figure([^>]*)>(.*?)<\/figure>/is',
            function ( $m ) {
                $inner = $m[2];
                $style = 'margin: 24px 0; padding: 0;';
                if ( stripos( $inner, '<figcaption' ) !== false ) {
                    $style = 'margin: 24px 0; padding: 0; background: #F4F6F9; border-radius: 6px; overflow: hidden;';
                }
                $inner = preg_replace(
                    '/<figcaption([^>]*)>/i',
                    '<figcaption$1 style="font-size: 13px; line-height: 1.5; color: #565C66; padding: 10px 14px 14px; margin: 0;">',
                    $inner
                );
                return '<figure' . $m[1] . ' style="' . $style . '">' . $inner . '</figure>';
            },
            $content
        );

        // Width/height attributes fight max-width in email clients.
        $content = preg_replace( '/<img([^>]*)\s+width\s*=\s*["\'][^"\']*["\']([^>]*)>/i', '<img$1$2>', $content );
        $content = preg_replace( '/<img([^>]*)\s+height\s*=\s*["\'][^"\']*["\']([^>]*)>/i', '<img$1$2>', $content );
        $content = preg_replace( '/\s+srcset\s*=\s*["\'][^"\']*["\']/i', '', $content );
        $content = preg_replace( '/\s+sizes\s*=\s*["\'][^"\']*["\']/i', '', $content );

        $content = preg_replace_callback(
            '/<img([^>]*?)(\s*\/?)>/i',
            function ( $m ) {
                $attrs = $m[1];
                $close = $m[2];
                $style = 'max-width: 100% !important; height: auto !important; display: block;';
                if ( preg_match( '/style=(["\'])(.*?)\1/i', $attrs, $sm ) ) {
                    $attrs = preg_replace( '/style=(["\'])(.*?)\1/i', '', $attrs );
                    $style = rtrim( $sm[2], '; ' ) . '; ' . $style;
                }
                $attrs = trim( preg_replace( '/\s+/', ' ', $attrs ) );
                return '<img ' . $attrs . ' style="' . $style . '"' . $close . '>';
            },
            $content
        );

        return $content;
    }

    /* -------------------------------------------------------------------------
     *  HELPER: Style Code Blocks for Email
     * ------------------------------------------------------------------------- */
    private static function style_code_blocks( $content ) {
        // Style for <pre> blocks (code blocks) - dark theme
        $pre_style = 'background-color: #141922; color: #E3E7EE; padding: 16px 20px; border-radius: 6px; overflow-x: auto; text-align: left; font-size: 13px; line-height: 1.5; margin: 20px 0;';
        
        // Style for <code> inside <pre> - inherit and use monospace
        $code_in_pre_style = 'background: none; color: inherit; padding: 0; font-family: ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, "Liberation Mono", monospace; font-size: inherit; white-space: pre-wrap; word-wrap: break-word;';
        
        // Style for inline <code> (not in pre) - subtle background
        $inline_code_style = 'background-color: #EDF0F5; color: #15181D; padding: 2px 6px; border-radius: 4px; font-family: ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, "Liberation Mono", monospace; font-size: 0.9em;';

        // First, handle <pre><code>...</code></pre> blocks
        $content = preg_replace_callback(
            '/<pre([^>]*)>\s*<code([^>]*)>(.*?)<\/code>\s*<\/pre>/is',
            function( $matches ) use ( $pre_style, $code_in_pre_style ) {
                $pre_attrs  = $matches[1];
                $code_attrs = $matches[2];
                $code_content = $matches[3];
                return "<pre{$pre_attrs} style=\"{$pre_style}\"><code{$code_attrs} style=\"{$code_in_pre_style}\">{$code_content}</code></pre>";
            },
            $content
        );

        // Handle <pre> blocks without <code> wrapper
        $content = preg_replace_callback(
            '/<pre([^>]*)>(?!\s*<code)(.*?)<\/pre>/is',
            function( $matches ) use ( $pre_style ) {
                $pre_attrs = $matches[1];
                $pre_content = $matches[2];
                // Skip if already styled
                if ( strpos( $pre_attrs, 'style=' ) !== false ) {
                    return $matches[0];
                }
                return "<pre{$pre_attrs} style=\"{$pre_style}\">{$pre_content}</pre>";
            },
            $content
        );

        // Handle inline <code> tags (not inside <pre>)
        // Use a marker to protect code blocks we've already processed
        $content = preg_replace( '/<pre([^>]*)>/i', '<!--PRE_START--><pre$1>', $content );
        $content = preg_replace( '/<\/pre>/i', '</pre><!--PRE_END-->', $content );
        
        // Split by markers and only process code tags outside of pre blocks
        $parts = preg_split( '/(<!--PRE_START-->.*?<!--PRE_END-->)/is', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
        
        foreach ( $parts as &$part ) {
            // Skip pre blocks
            if ( strpos( $part, '<!--PRE_START-->' ) === 0 ) {
                continue;
            }
            // Style inline code tags
            $part = preg_replace_callback(
                '/<code([^>]*)>(.*?)<\/code>/is',
                function( $matches ) use ( $inline_code_style ) {
                    $code_attrs = $matches[1];
                    $code_content = $matches[2];
                    // Skip if already styled
                    if ( strpos( $code_attrs, 'style=' ) !== false ) {
                        return $matches[0];
                    }
                    return "<code{$code_attrs} style=\"{$inline_code_style}\">{$code_content}</code>";
                },
                $part
            );
        }
        
        $content = implode( '', $parts );
        
        // Remove markers
        $content = str_replace( [ '<!--PRE_START-->', '<!--PRE_END-->' ], '', $content );

        return $content;
    }

    /* -------------------------------------------------------------------------
     *  HELPER: Generate Secure Unsubscribe URL
     * ------------------------------------------------------------------------- */
    public static function generate_unsubscribe_url( $user_id ) {
        $user = get_user_by( 'ID', $user_id );
        if ( ! $user ) {
            return '';
        }

        $token = wp_hash( $user->user_registered );
        return add_query_arg( [
            'id'     => $user_id,
            'email'  => $user->user_email,
            'token'  => $token,
            'action' => 'unsubscribe'
        ], rest_url( 'captaincore/v1/email/subscription' ) );
    }

    /* -------------------------------------------------------------------------
     *  NEW POST NOTIFICATION (Newsletter to Subscribers)
     *  $context: 'newsletter' (default) or 'review' (for editor review)
     * ------------------------------------------------------------------------- */
    static public function send_new_post_notification( $post_id, $user, $context = 'newsletter' ) {
        $post = get_post( $post_id );
        if ( ! $post || ! $user ) {
            return;
        }

        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';

        // Get post data
        $post_title   = get_the_title( $post );
        $post_content = apply_filters( 'the_content', $post->post_content );
        $post_content = self::make_images_responsive( $post_content );
        $post_content = self::style_code_blocks( $post_content );
        $permalink    = get_permalink( $post );
        $author       = get_the_author_meta( 'display_name', $post->post_author );
        $featured_img = get_the_post_thumbnail_url( $post, 'large' );
        $unsubscribe  = self::generate_unsubscribe_url( $user->ID );
        
        // Get post date - use published date if available, otherwise modified date
        $post_date_obj = $post->post_date ? new \DateTime( $post->post_date ) : new \DateTime( $post->post_modified );
        $post_date     = $post_date_obj->format( 'F j, Y' );

        // Set subject line based on context
        $subject_prefix = ( $context === 'review' ) ? '[Ready for review]' : '[New post]';

        // Build featured image HTML
        $featured_html = '';
        if ( $featured_img ) {
            $featured_html = "
                <div style='margin-bottom: 25px;'>
                    <img src='{$featured_img}' alt='" . esc_attr( $post_title ) . "' style='width: 100%; height: auto; display: block; border-radius: 4px;'>
                </div>
            ";
        }

        // Build content HTML
        $content_html = "
            {$featured_html}
            <div style='font-size: 16px; line-height: 1.6; color: #565C66; text-align: left;'>
                {$post_content}
            </div>
            <div style='margin-top: 30px; padding-top: 20px; border-top: 1px solid #E3E7EE; text-align: center;'>
                <p style='margin: 0;'>
                    <a href='{$permalink}' style='color: {$brand_color}; text-decoration: none; font-weight: 600;'>View on website &rarr;</a>
                </p>
            </div>
        ";

        // Decode HTML entities in title for subject line (e.g., &#8211; -> –)
        $subject_title = html_entity_decode( $post_title, ENT_QUOTES, 'UTF-8' );

        // Replies to the blast go to the WordPress admin email (Settings →
        // General), not the SMTP sending address.
        $admin_email = get_option( 'admin_email' );
        $headers     = $admin_email ? [ 'Reply-To: ' . get_bloginfo( 'name' ) . " <{$admin_email}>" ] : [];

        self::send_email_with_layout(
            $user->user_email,
            "{$subject_prefix} {$subject_title}",
            $post_title,
            "{$post_date} &bull; By {$author}",
            $content_html,
            $headers,
            $unsubscribe,
            false  // Hide support footer for blog posts
        );
    }

    /* -------------------------------------------------------------------------
     *  STATUS PAGE: an incident update / a published postmortem (StatusPage)
     * ------------------------------------------------------------------------- */
    static public function send_status_update( $to, $incident, $update, $unsubscribe_url ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $label       = StatusPage::status_label( $update->status );
        $tones       = [
            'resolved' => '#1F8F55', 'completed' => '#1F8F55', 'monitoring' => '#2563EB', 'verifying' => '#2563EB',
            'identified' => '#C2410C', 'investigating' => '#B91C1C', 'scheduled' => '#6D28D9', 'in_progress' => '#6D28D9',
        ];
        $tone        = $tones[ $update->status ] ?? $brand_color;
        $when        = esc_html( StatusPage::local( $update->created_at ) );
        $body        = StatusPage::html( $update->body );
        $url         = esc_url( StatusPage::incident_url( $incident ) );

        // Earlier updates, newest first, so a late subscriber has the story.
        $earlier = '';
        foreach ( StatusPage::updates( $incident->status_incident_id ) as $u ) {
            if ( (int) $u->status_update_id === (int) $update->status_update_id ) {
                continue;
            }
            $earlier .= "<div style='padding: 14px 0; border-top: 1px solid #E3E7EE;'>
                <div style='font-size: 13px; color: #666D7A; margin-bottom: 4px;'><strong style='color: #15181D;'>" . esc_html( StatusPage::status_label( $u->status ) ) . "</strong> &middot; " . esc_html( StatusPage::local( $u->created_at ) ) . "</div>
                <div style='font-size: 14px; line-height: 1.55; color: #565C66;'>" . StatusPage::html( $u->body ) . "</div>
            </div>";
        }
        if ( $earlier !== '' ) {
            $earlier = "<div style='margin-top: 28px; text-align: left;'><div style='font-size: 12px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #A3ACB9; margin-bottom: 4px;'>Earlier updates</div>{$earlier}</div>";
        }
        $schedule = '';
        if ( $incident->kind === 'maintenance' && $incident->scheduled_for ) {
            $schedule = "<p style='margin: 0 0 16px; font-size: 14px; color: #666D7A;'>Scheduled " . esc_html( StatusPage::local( $incident->scheduled_for ) ) . ( $incident->scheduled_until ? ' until ' . esc_html( StatusPage::local( $incident->scheduled_until ) ) : '' ) . "</p>";
        }

        $content = "
            <div style='text-align: left;'>
                <p style='margin: 0 0 16px;'><span style='display: inline-block; padding: 4px 12px; border-radius: 999px; background: {$tone}; color: #ffffff; font-size: 13px; font-weight: 700;'>" . esc_html( $label ) . "</span> <span style='font-size: 13px; color: #666D7A;'>&nbsp;{$when}</span></p>
                {$schedule}
                <div style='font-size: 16px; line-height: 1.6; color: #565C66;'>{$body}</div>
                <p style='margin: 28px 0 0; text-align: center;'><a href='{$url}' style='display: inline-block; background: {$brand_color}; color: #ffffff; text-decoration: none; font-weight: 600; padding: 11px 22px; border-radius: 8px;'>View status page</a></p>
                {$earlier}
            </div>";

        $name    = StatusPage::name();
        $subject = "[{$name} status] " . html_entity_decode( $incident->title, ENT_QUOTES, 'UTF-8' ) . " - {$label}";
        self::send_email_with_layout( $to, $subject, $incident->title, "{$name} status update", $content, self::status_headers( $unsubscribe_url ), esc_url( $unsubscribe_url ), false );
    }

    static public function send_status_postmortem( $to, $incident, $unsubscribe_url ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $url         = esc_url( StatusPage::incident_url( $incident ) );
        $when        = esc_html( StatusPage::local( $incident->started_at, 'M j, Y' ) );
        $content     = "
            <div style='text-align: left;'>
                <p style='margin: 0 0 16px; font-size: 13px; color: #666D7A;'>Postmortem for the incident on {$when}</p>
                <div style='font-size: 16px; line-height: 1.6; color: #565C66;'>" . StatusPage::html( $incident->postmortem ) . "</div>
                <p style='margin: 28px 0 0; text-align: center;'><a href='{$url}' style='display: inline-block; background: {$brand_color}; color: #ffffff; text-decoration: none; font-weight: 600; padding: 11px 22px; border-radius: 8px;'>View on the status page</a></p>
            </div>";
        $name    = StatusPage::name();
        $subject = "[{$name} status] Postmortem: " . html_entity_decode( $incident->title, ENT_QUOTES, 'UTF-8' );
        self::send_email_with_layout( $to, $subject, $incident->title, 'Postmortem', $content, self::status_headers( $unsubscribe_url ), esc_url( $unsubscribe_url ), false );
    }

    /** Reply-To support, plus RFC 8058 one-click unsubscribe (Gmail and Yahoo want it on bulk mail). */
    private static function status_headers( $unsubscribe_url ) {
        $admin_email = get_option( 'admin_email' );
        $headers     = $admin_email ? [ 'Reply-To: ' . get_bloginfo( 'name' ) . " <{$admin_email}>" ] : [];
        if ( $unsubscribe_url ) {
            $headers[] = 'List-Unsubscribe: <' . $unsubscribe_url . '>';
            $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        }
        return $headers;
    }

    /* -------------------------------------------------------------------------
     *  HELPER: Generate Order Summary with Refund HTML
     * ------------------------------------------------------------------------- */
    private static function get_order_summary_with_refund_html( $order, $refund, $brand_color ) {
        $items_html = '';
        $currency   = $order->get_currency();

        // Get the original order items
        foreach ( $order->get_items() as $item_id => $item ) {
            $product_name = $item->get_name();
            $qty          = $item->get_quantity();
            $total_price  = wc_price( $item->get_total(), array( 'currency' => $currency ) );
            
            // Get item meta (like plan details)
            $meta_data = $item->get_meta_data();
            $details   = '';
            foreach ( $meta_data as $meta ) {
                if ( $meta->key === 'Details' ) {
                    $details = '<div style="font-size: 12px; color: #666D7A; margin-top: 4px;">' . nl2br( esc_html( $meta->value ) ) . '</div>';
                }
            }

            $items_html .= "
            <tr>
                <td style='padding: 12px 0; border-bottom: 1px solid #E3E7EE; text-align: left;'>
                    <div style='font-weight: 600; color: #15181D;'>{$product_name}</div>
                    {$details}
                </td>
                <td style='padding: 12px 0; border-bottom: 1px solid #E3E7EE; text-align: center; vertical-align: top; color: #666D7A; width: 60px;'>
                    x{$qty}
                </td>
                <td style='padding: 12px 0; border-bottom: 1px solid #E3E7EE; font-family: \"JetBrains Mono\", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; text-align: right; vertical-align: top; color: #15181D; width: 1%; white-space: nowrap;'>
                    {$total_price}
                </td>
            </tr>";
        }

        // Calculate totals
        $subtotal       = wc_price( $order->get_subtotal(), array( 'currency' => $currency ) );
        $refund_amount  = wc_price( abs( $refund->get_amount() ), array( 'currency' => $currency ) );
        $refund_reason  = $refund->get_reason();
        $order_total    = (float) $order->get_total();
        $total_refunded = (float) $order->get_total_refunded();
        $new_total      = wc_price( max( 0, $order_total - $total_refunded ), array( 'currency' => $currency ) );
        $original_total = wc_price( $order_total, array( 'currency' => $currency ) );

        // Refund reason row
        $reason_html = '';
        if ( ! empty( $refund_reason ) ) {
            $reason_html = "<div style='font-size: 12px; color: #666D7A; margin-top: 2px;'>" . esc_html( $refund_reason ) . "</div>";
        }

        $order_date = $order->get_date_created()->date( 'F j, Y' );

        return "
        <h3 style='margin: 0 0 5px; font-size: 14px; text-transform: uppercase; letter-spacing: 0.05em; color: #A3ACB9; text-align: left;'>Order Summary</h3>
        <p style='margin: 0 0 15px; font-size: 14px; color: #666D7A; text-align: left;'>Order #{$order->get_id()} ({$order_date})</p>
        <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
            <tr style='border-bottom: 2px solid #E3E7EE;'>
                <td style='padding: 8px 0; font-weight: 600; color: #666D7A; text-align: left;'>Product</td>
                <td style='padding: 8px 0; font-weight: 600; color: #666D7A; text-align: center; width: 60px;'>Qty</td>
                <td style='padding: 8px 0; font-weight: 600; color: #666D7A; text-align: right;'>Price</td>
            </tr>
            {$items_html}
            <tr>
                <td colspan='2' style='padding: 12px 0 8px; color: #666D7A; text-align: right; border-bottom: 1px solid #E3E7EE;'>Subtotal:</td>
                <td style='font-family: \"JetBrains Mono\", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; padding: 12px 0 8px; color: #15181D; text-align: right; white-space: nowrap; border-bottom: 1px solid #E3E7EE;'>{$subtotal}</td>
            </tr>
            <tr>
                <td colspan='2' style='padding: 8px 0; text-align: right; border-bottom: 1px solid #E3E7EE;'>
                    <span style='color: #666D7A;'>Refund:</span>
                    {$reason_html}
                </td>
                <td style='font-family: \"JetBrains Mono\", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; padding: 8px 0; color: #BF3B2E; text-align: right; white-space: nowrap; border-bottom: 1px solid #E3E7EE; vertical-align: top;'>-{$refund_amount}</td>
            </tr>
            <tr>
                <td colspan='2' style='padding: 15px 0 0; font-weight: 700; color: #15181D; text-align: right;'>Total:</td>
                <td style='padding: 15px 0 0; text-align: right; white-space: nowrap;'>
                    <span style='text-decoration: line-through; color: #A3ACB9;'>{$original_total}</span>
                    <span style='font-weight: 700; color: {$brand_color}; margin-left: 8px;'>{$new_total}</span>
                </td>
            </tr>
        </table>";
    }

    /* -------------------------------------------------------------------------
     *  CUSTOMER REFUND NOTIFICATION
     * ------------------------------------------------------------------------- */
    static public function send_customer_refund( $order_id, $refund_id ) {
        $order  = wc_get_order( $order_id );
        $refund = wc_get_order( $refund_id );
        
        if ( ! $order || ! $refund ) return;

        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $site_name   = get_bloginfo( 'name' );
        $admin_email = get_option( 'admin_email' );

        // Add Admin as BCC
        $headers = [ "Bcc: $admin_email" ];

        $refund_amount = wc_price( abs( $refund->get_amount() ), array( 'currency' => $order->get_currency() ) );
        $date          = $refund->get_date_created()->date( 'F j, Y' );
        $billing       = $order->get_address( 'billing' );
        $email         = $billing['email'];

        if ( empty( $email ) ) {
            $user  = get_user_by( 'id', $order->get_customer_id() );
            $email = $user->user_email;
        }

        // Add additional emails from account if available
        $account_id = $order->get_meta( 'captaincore_account_id' );
        if ( $account_id ) {
            $account = ( new Accounts )->get( $account_id );
            if ( $account ) {
                $plan = json_decode( $account->plan );
                if ( ! empty( $plan->additional_emails ) ) {
                    $email .= ", {$plan->additional_emails}";
                }
            }
        }

        $order_summary_html = self::get_order_summary_with_refund_html( $order, $refund, $brand_color );
        $billing_html       = self::get_billing_address_html( $order );

        // Check if this is a full or partial refund
        $order_total      = (float) $order->get_total();
        $total_refunded   = (float) $order->get_total_refunded();
        $is_full_refund   = ( $total_refunded >= $order_total );
        $refund_type_text = $is_full_refund ? 'Full Refund' : 'Partial Refund';

        $intro_html = "
            <div style='text-align: center; margin-bottom: 20px;'>
                <div style='display: inline-block; background-color: #EAF0FB; color: #123E8C; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                    {$refund_type_text}
                </div>
            </div>
            <div style='text-align: center; margin-bottom: 40px;'>
                <div style='font-family: \"JetBrains Mono\", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; margin-bottom: 10px; font-size: 36px; font-weight: 700; color: {$brand_color};'>{$refund_amount}</div>
                <div style='color: #666D7A; font-size: 14px;'>A refund has been issued to your original payment method.</div>
            </div>
        ";

        self::send_email_with_layout( 
            $email, 
            "Refund for Order #{$order_id}", 
            "Refund Issued", 
            $date, 
            $intro_html . $order_summary_html . $billing_html,
            $headers
        );
    }

    /* -------------------------------------------------------------------------
     *  CORE CHECKSUM FAILURE ALERT (Admin Notify)
     * ------------------------------------------------------------------------- */
    /* -------------------------------------------------------------------------
     *  MONITOR AUTO-RECOVERY (Admin Notify)
     *  One email per attempt: what the probe found, what was done about it and
     *  whether the site answered afterwards. See app/MonitorRecoveries.php.
     * ------------------------------------------------------------------------- */
    static public function send_monitor_recovery_alert( $recovery, $site_name, $to_email = '' ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $to_email    = ! empty( $to_email ) ? $to_email : get_option( 'admin_email' );
        $probe       = ! empty( $recovery->probe ) ? json_decode( $recovery->probe ) : (object) [];
        $bot_flood   = MonitorRecoveries::detect_bot_flood( ! empty( $recovery->ssh_ok ), $probe );
        $is_php_only = stripos( (string) ( $recovery->error ?? '' ), 'PHP probe failed' ) === 0;
        $environment = $recovery->environment ?: 'Production';
        $env_label   = strtolower( $environment ) === 'production' ? '' : " ({$environment})";

        $red   = [ '#F6E0DD', '#BF3B2E' ];
        $amber = [ '#F7EFDB', '#B0761B' ];
        $green = [ '#E2F0E9', '#166B42' ];
        if ( $recovery->action === 'restarted' && $recovery->outcome === 'restored' ) {
            $badge   = [ 'Restored', $green ];
            $subject = "Monitor recovery: {$site_name}{$env_label} restored after PHP restart";
            $intro   = $is_php_only
                ? 'The uptime monitor found PHP unresponsive on this site (while the cached homepage kept serving 200), restarted PHP, and PHP is answering again.'
                : 'The uptime monitor found this site down with its PHP workers saturated, restarted PHP, and the site is answering again.';
        } elseif ( $recovery->action === 'restarted' ) {
            $badge   = [ 'Still Down', $red ];
            $subject = "Monitor recovery: {$site_name}{$env_label} still down after PHP restart";
            $intro   = $is_php_only
                ? 'The uptime monitor restarted PHP after the uncached PHP probe failed, but PHP was still unresponsive afterwards. It needs a look.'
                : 'The uptime monitor restarted PHP on this site, but it still was not answering afterwards. It needs a look.';
        } elseif ( $recovery->action === 'failed' ) {
            $badge   = [ 'Restart Failed', $red ];
            $subject = "Monitor recovery: PHP restart failed for {$site_name}{$env_label}";
            $intro   = 'The uptime monitor tried to restart PHP on this site, but the request did not go through. It needs a look.';
        } else {
            $badge   = [ 'Not Restarted', $amber ];
            $subject = "Monitor recovery: {$site_name}{$env_label} is down, PHP not restarted";
            $intro   = 'The uptime monitor checked this site after it failed twice in a row. A PHP restart would not help with what it found, so none was attempted.';
        }
        if ( $bot_flood ) {
            $subject .= ' (likely bot flood)';
        }

        $row = function( $label, $value, $last = false ) {
            $pad = $last ? '' : 'padding-bottom: 10px; ';
            return "<tr><td width='160' style='{$pad}color: #666D7A; font-size: 14px;'>" . esc_html( $label ) . "</td><td style='{$pad}color: #15181D; font-weight: 600; text-align: right;'>{$value}</td></tr>";
        };
        $card = function( $title, $rows ) {
            return "
                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <div style='margin-bottom: 12px;'><strong style='font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>{$title}</strong></div>
                    <table width='100%' cellpadding='0' cellspacing='0'>{$rows}</table>
                </div>";
        };

        $failure = esc_html( $recovery->http_code ?: '000' );
        if ( empty( $recovery->error ) && in_array( (string) $recovery->http_code, [ '200', '301' ], true ) ) {
            // The monitor fails a 200 whose page never reaches its closing </html>.
            $failure .= " &middot; <span style='font-weight: 400;'>page cut off before &lt;/html&gt;</span>";
        }
        if ( ! empty( $recovery->error ) ) {
            $failure .= " &middot; <span style='font-weight: 400;'>" . esc_html( wp_trim_words( $recovery->error, 14 ) ) . "</span>";
        }
        $site_rows  = $row( 'Site', esc_html( $site_name ) );
        $site_rows .= $row( 'URL', "<a href='" . esc_url( $recovery->url ) . "' style='color: {$brand_color}; text-decoration: none;'>" . esc_html( $recovery->url ) . "</a>" );
        $site_rows .= $row( 'Environment', esc_html( $environment ) );
        $site_rows .= $row( 'Failure', $failure );
        $site_rows .= $row( 'Failed monitor runs', (int) $recovery->failed_checks );
        $site_rows .= $row( 'Attempt', (int) $recovery->attempt . ' of 3', true );

        if ( ! empty( $recovery->ssh_ok ) ) {
            $workers     = esc_html( MonitorRecoveries::describe_workers( $recovery->busy_workers, $recovery->max_workers ) );
            $probe_rows  = $row( 'PHP workers', $recovery->saturated ? "<span style='color: #BF3B2E;'>{$workers}</span>" : $workers );
            $probe_rows .= $row( 'PHP-FPM processes', esc_html( $probe->fpm_processes ?? '?' ) );
            // human_time_diff() reads a $to of 0 as "now", so an idle pool (0
            // seconds) printed the time since 1970. Measure back from now instead.
            $oldest      = isset( $probe->fpm_oldest_seconds ) ? (int) $probe->fpm_oldest_seconds : null;
            $probe_rows .= $row( 'Longest running worker', $oldest === null ? '?' : ( $oldest > 0 ? esc_html( human_time_diff( time() - $oldest, time() ) ) : 'None running' ) );
            $probe_rows .= $row( 'Load average', esc_html( ( $probe->load_1 ?? '?' ) . ' / ' . ( $probe->cpus ?? '?' ) . ' CPUs' ) );
            $has_traffic = ! empty( $probe->access_sample_count ) && (int) $probe->access_sample_count > 0;
            $has_wconns  = ! empty( $probe->error_worker_conns ) && (int) $probe->error_worker_conns > 0;
            $probe_rows .= $row( 'PHP-FPM running since', esc_html( $probe->fpm_master_started ?? '?' ), ! $has_traffic && ! $has_wconns );
            if ( $has_traffic ) {
                $rate_txt    = esc_html( ( $probe->access_req_per_sec ?? '0' ) . ' req/s' ) . ' (' . (int) ( $probe->access_unique_ips ?? 0 ) . ' unique IPs)';
                $probe_rows .= $row( 'Recent traffic', $bot_flood ? "<span style='color: #BF3B2E;'>{$rate_txt}</span>" : $rate_txt );
                if ( ! empty( $probe->access_top_path ) ) {
                    $top_txt     = esc_html( $probe->access_top_path ) . ' (' . (int) ( $probe->access_top_path_pct ?? 0 ) . '%)';
                    $probe_rows .= $row( 'Top path', $top_txt, ! $has_wconns );
                }
            }
            if ( $has_wconns ) {
                $probe_rows .= $row( 'Nginx worker alerts', "<span style='color: #BF3B2E;'>" . (int) $probe->error_worker_conns . ' worker_connections exhausted</span>', true );
            }
        } else {
            $probe_rows = $row( 'SSH', "<span style='color: #BF3B2E;'>Could not connect</span>" . ( ! empty( $probe->ssh_error ) ? ' &middot; ' . esc_html( wp_trim_words( $probe->ssh_error, 12 ) ) : '' ), true );
        }

        $flood_callout = '';
        if ( $bot_flood ) {
            $path_hint = ! empty( $bot_flood['top_path'] )
                ? " and adding a path challenge rule for <code>" . esc_html( $bot_flood['top_path'] ) . "</code>"
                : '';
            $flood_callout = "
                <div style='background-color: #FEF7EC; border: 1px solid #F0D09A; border-radius: 6px; padding: 16px 20px; margin-bottom: 25px; color: #7C4D0E; font-size: 14px; line-height: 1.5;'>
                    <strong style='display: block; margin-bottom: 4px;'>Likely bot or scraper flood</strong>
                    " . esc_html( $bot_flood['summary'] ) . ". Restarting PHP alone may not hold while the flood continues. Consider raising Kinsta Bot Protection to <strong>Challenge bots</strong>{$path_hint}.
                </div>";
        }

        if ( $recovery->action === 'restarted' ) {
            $action_rows  = $row( 'Action', 'PHP restarted through Kinsta' );
            $action_rows .= $row( 'Operation', esc_html( $recovery->operation_status === '200' ? 'Completed' : ( $recovery->operation_status ?: 'Unknown' ) ) );
            $after        = $recovery->outcome === 'restored'
                ? "<span style='color: #166B42;'>" . esc_html( $recovery->after_http_code ) . " &middot; answering</span>"
                : "<span style='color: #BF3B2E;'>" . esc_html( $recovery->after_http_code ?: '000' ) . "</span>" . ( ! empty( $recovery->after_error ) ? ' &middot; ' . esc_html( wp_trim_words( $recovery->after_error, 12 ) ) : '' );
            $action_rows .= $row( 'Check after restart', $after, true );
        } else {
            $action_rows  = $row( 'Action', $recovery->action === 'failed' ? 'PHP restart requested, not accepted' : 'None' );
            $action_rows .= $row( 'Reason', esc_html( $recovery->reason ?: '' ), true );
        }

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <div style='text-align: center; margin-bottom: 25px;'>
                    <div style='display: inline-block; background-color: {$badge[1][0]}; color: {$badge[1][1]}; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>{$badge[0]}</div>
                </div>
                <p style='margin-bottom: 25px;'>{$intro}</p>
                {$flood_callout}
                " . $card( 'Site', $site_rows ) . "
                " . $card( 'PHP probe', $probe_rows ) . "
                " . $card( 'Recovery', $action_rows ) . "
            </div>
        ";

        self::send_email_with_layout( $to_email, $subject, "Monitor Auto-Recovery", $site_name, $content_html );
    }

    static public function send_checksum_alert( $site_name, $environment_name, $home_url, $checksum_details ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $admin_email = get_option( 'admin_email' );

        $modified = $checksum_details->modified ?? [];
        $extra    = $checksum_details->extra ?? [];

        // Build file list rows
        $file_rows = '';
        foreach ( $modified as $file ) {
            $file_rows .= "
                <tr>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; color: #15181D; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px;'>" . esc_html( $file ) . "</td>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; text-align: right;'>
                        <span style='display: inline-block; background-color: #F6E0DD; color: #BF3B2E; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 9999px; text-transform: uppercase;'>Modified</span>
                    </td>
                </tr>";
        }
        foreach ( $extra as $file ) {
            $file_rows .= "
                <tr>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; color: #15181D; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px;'>" . esc_html( $file ) . "</td>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; text-align: right;'>
                        <span style='display: inline-block; background-color: #F7EFDB; color: #B0761B; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 9999px; text-transform: uppercase;'>Should not exist</span>
                    </td>
                </tr>";
        }

        $site_url_html = '';
        if ( ! empty( $home_url ) ) {
            $site_url_html = "
                <tr>
                    <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>URL</td>
                    <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>
                        <a href='" . esc_url( $home_url ) . "' style='color: {$brand_color}; text-decoration: none;'>" . esc_html( $home_url ) . "</a>
                    </td>
                </tr>";
        }

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <div style='text-align: center; margin-bottom: 25px;'>
                    <div style='display: inline-block; background-color: #F6E0DD; color: #BF3B2E; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        Checksum Failed
                    </div>
                </div>

                <p style='margin-bottom: 25px;'>Core file verification has detected unexpected changes. This could indicate a compromised site.</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $site_name ) . "</td>
                        </tr>
                        {$site_url_html}
                        <tr>
                            <td width='120' style='color: #666D7A; font-size: 14px;'>Environment</td>
                            <td style='color: #15181D; font-weight: 600; text-align: right;'>{$environment_name}</td>
                        </tr>
                    </table>
                </div>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; overflow: hidden; margin-bottom: 25px;'>
                    <div style='padding: 12px 12px 8px; border-bottom: 2px solid #E3E7EE;'>
                        <strong style='font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Affected Files</strong>
                    </div>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        {$file_rows}
                    </table>
                </div>
            </div>
        ";

        self::send_email_with_layout(
            $admin_email,
            "Security Alert: Core checksum failed on {$site_name}",
            "Core Integrity Alert",
            $site_name,
            $content_html
        );
    }

    /* -------------------------------------------------------------------------
     *  SESSION ANOMALY ALERT (Admin Notify) — Phase 2 compromise telemetry.
     *  Sent only for high/critical changes in admin sessions or account privileges.
     *  Detection is delta-gated, so this fires on a CHANGE, not daily for a standing state.
     * ------------------------------------------------------------------------- */
    static public function send_session_anomaly_alert( $site_name, $environment_name, $home_url, $max_severity, $anomalies ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $admin_email = get_option( 'admin_email' );

        $sev_style = [
            'critical' => [ '#F6E0DD', '#BF3B2E' ],
            'high'     => [ '#F7E6D9', '#C05C24' ],
            'medium'   => [ '#F7EFDB', '#B0761B' ],
            'low'      => [ '#E3E7EE', '#565C66' ],
        ];

        $rows = '';
        foreach ( (array) $anomalies as $a ) {
            $a   = (array) $a;
            $sev = $a['severity'] ?? 'low';
            list( $bg, $fg ) = $sev_style[ $sev ] ?? $sev_style['low'];
            $rows .= "
                <tr>
                    <td style='padding: 10px 12px; border-bottom: 1px solid #E3E7EE; vertical-align: top; white-space: nowrap;'>
                        <span style='display: inline-block; background-color: {$bg}; color: {$fg}; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 9999px; text-transform: uppercase;'>" . esc_html( $sev ) . "</span>
                    </td>
                    <td style='padding: 10px 12px; border-bottom: 1px solid #E3E7EE; color: #15181D; font-size: 14px; line-height: 1.5;'>" . esc_html( $a['detail'] ?? '' ) . "</td>
                </tr>";
        }

        list( $hbg, $hfg ) = $sev_style[ $max_severity ] ?? $sev_style['low'];

        $site_url_html = '';
        if ( ! empty( $home_url ) ) {
            $site_url_html = "
                <tr>
                    <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>URL</td>
                    <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>
                        <a href='" . esc_url( $home_url ) . "' style='color: {$brand_color}; text-decoration: none;'>" . esc_html( $home_url ) . "</a>
                    </td>
                </tr>";
        }

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <div style='text-align: center; margin-bottom: 25px;'>
                    <div style='display: inline-block; background-color: {$hbg}; color: {$hfg}; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        " . esc_html( ucfirst( $max_severity ) ) . " Session Anomaly
                    </div>
                </div>

                <p style='margin-bottom: 25px;'>A change in administrator sessions or account privileges was detected on this site. This can indicate a compromised account, an injected-capability backdoor, or an unexpected privilege escalation. Review the changes below.</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $site_name ) . "</td>
                        </tr>
                        {$site_url_html}
                        <tr>
                            <td width='120' style='color: #666D7A; font-size: 14px;'>Environment</td>
                            <td style='color: #15181D; font-weight: 600; text-align: right;'>{$environment_name}</td>
                        </tr>
                    </table>
                </div>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; overflow: hidden; margin-bottom: 25px;'>
                    <div style='padding: 12px 12px 8px; border-bottom: 2px solid #E3E7EE;'>
                        <strong style='font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Detected Changes</strong>
                    </div>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        {$rows}
                    </table>
                </div>
            </div>
        ";

        self::send_email_with_layout(
            $admin_email,
            "Security Alert: " . ucfirst( $max_severity ) . " session anomaly on {$site_name}",
            "Session Anomaly Alert",
            $site_name,
            $content_html
        );
    }

    // Severity badge palette shared by the session-anomaly alert + digest.
    private static $session_sev_style = [
        'critical' => [ '#F6E0DD', '#BF3B2E' ],
        'high'     => [ '#F7E6D9', '#C05C24' ],
        'medium'   => [ '#F7EFDB', '#B0761B' ],
        'low'      => [ '#E3E7EE', '#565C66' ],
    ];

    private static function session_anomaly_rows_html( $anomalies ) {
        $rows = '';
        foreach ( (array) $anomalies as $a ) {
            $a   = (array) $a;
            $sev = $a['severity'] ?? 'low';
            list( $bg, $fg ) = self::$session_sev_style[ $sev ] ?? self::$session_sev_style['low'];
            $rows .= "
                <tr>
                    <td style='padding: 10px 12px; border-bottom: 1px solid #E3E7EE; vertical-align: top; white-space: nowrap;'>
                        <span style='display: inline-block; background-color: {$bg}; color: {$fg}; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 9999px; text-transform: uppercase;'>" . esc_html( $sev ) . "</span>
                    </td>
                    <td style='padding: 10px 12px; border-bottom: 1px solid #E3E7EE; color: #15181D; font-size: 14px; line-height: 1.5;'>" . esc_html( $a['detail'] ?? '' ) . "</td>
                </tr>";
        }
        return $rows;
    }

    /* -------------------------------------------------------------------------
     *  SESSION ANOMALY DIGEST (Admin Notify) — one email covering N environments.
     *  Sent hourly by `wp captaincore session-alerts` (system cron). $items is a list of
     *  [ site_name, environment, home_url, max_severity, collected_at, anomalies[] ].
     * ------------------------------------------------------------------------- */
    static public function send_session_anomaly_digest( $to, $items ) {
        $items = array_values( (array) $items );
        if ( empty( $items ) ) {
            return false;
        }
        $brand_color = '#123E8C';
        $count       = count( $items );

        $cards = '';
        foreach ( $items as $it ) {
            $it   = (array) $it;
            $sev  = $it['max_severity'] ?? 'low';
            list( $hbg, $hfg ) = self::$session_sev_style[ $sev ] ?? self::$session_sev_style['low'];
            $env  = esc_html( $it['environment'] ?? '' );
            $when = ! empty( $it['collected_at'] ) ? esc_html( $it['collected_at'] ) . ' UTC' : '';
            $url  = $it['home_url'] ?? '';
            // Heading is the environment's home_url host (distinct per environment), not the
            // shared site name — so Production and Staging cards are clearly different.
            $label     = $url ? preg_replace( '#^https?://#', '', rtrim( $url, '/' ) ) : ( $it['site_name'] ?? '' );
            $label     = esc_html( $label );
            $site_link = $url ? "<a href='" . esc_url( $url ) . "' style='color: {$brand_color}; text-decoration: none;'>{$label}</a>" : $label;
            $rows = self::session_anomaly_rows_html( $it['anomalies'] ?? [] );

            $cards .= "
                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; overflow: hidden; margin-bottom: 20px;'>
                    <div style='padding: 14px 16px; border-bottom: 1px solid #E3E7EE; display: flex; justify-content: space-between;'>
                        <span style='font-size: 16px; font-weight: 700; color: #15181D;'>{$site_link}</span>
                        <span style='display: inline-block; background-color: {$hbg}; color: {$hfg}; font-size: 11px; font-weight: 700; padding: 3px 10px; border-radius: 9999px; text-transform: uppercase; float: right;'>" . esc_html( $sev ) . "</span>
                    </div>
                    <div style='padding: 6px 16px; color: #666D7A; font-size: 13px;'>{$env}" . ( $when ? " &middot; {$when}" : '' ) . "</div>
                    <table width='100%' cellpadding='0' cellspacing='0'>{$rows}</table>
                </div>";
        }

        $plural = $count === 1 ? 'environment' : 'environments';
        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p style='margin-bottom: 25px;'>Session / privilege change-detection flagged <strong>{$count} {$plural}</strong> since the last digest. Each item is a CHANGE from the prior daily snapshot — a new admin-capable account, a role gaining takeover capabilities, an injected-capability backdoor, or an admin session/IP spike. Review the changes below.</p>
                {$cards}
            </div>
        ";

        self::send_email_with_layout(
            $to,
            "Security Alert: session anomalies on {$count} {$plural}",
            "Session Anomaly Digest",
            "{$count} {$plural} flagged",
            $content_html
        );
        return true;
    }

    /* -------------------------------------------------------------------------
     *  PLUGIN CHECKSUM FAILURE ALERT (Admin Notify)
     * ------------------------------------------------------------------------- */
    static public function send_plugin_checksum_alert( $site_name, $environment_name, $home_url, $plugin_checksum_details ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $admin_email = get_option( 'admin_email' );

        $modified      = $plugin_checksum_details->modified ?? [];
        $skipped_count = (int) ( $plugin_checksum_details->skipped_count ?? 0 );

        // Build file list rows — each row shows plugin slug/file and a colored
        // badge for the specific failure message ("File content has changed",
        // "File was added", "File was deleted", or a generic "Mismatch" fallback).
        $file_rows = '';
        foreach ( $modified as $entry ) {
            $slug    = esc_html( $entry->slug ?? '' );
            $file    = esc_html( $entry->file ?? '' );
            $message = $entry->message ?? '';

            switch ( $message ) {
                case 'File was added':
                    $badge_bg    = '#F7EFDB';
                    $badge_color = '#B0761B';
                    $badge_text  = 'Added';
                    break;
                case 'File was deleted':
                    $badge_bg    = '#EAF0FB';
                    $badge_color = '#123E8C';
                    $badge_text  = 'Deleted';
                    break;
                case 'File content has changed':
                case 'Checksum does not match':
                    $badge_bg    = '#F6E0DD';
                    $badge_color = '#BF3B2E';
                    $badge_text  = 'Modified';
                    break;
                default:
                    $badge_bg    = '#F6E0DD';
                    $badge_color = '#BF3B2E';
                    $badge_text  = esc_html( $message ?: 'Mismatch' );
                    break;
            }

            $file_rows .= "
                <tr>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; color: #15181D; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px;'>{$slug}/{$file}</td>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; text-align: right;'>
                        <span style='display: inline-block; background-color: {$badge_bg}; color: {$badge_color}; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 9999px; text-transform: uppercase;'>{$badge_text}</span>
                    </td>
                </tr>";
        }

        $site_url_html = '';
        if ( ! empty( $home_url ) ) {
            $site_url_html = "
                <tr>
                    <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>URL</td>
                    <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>
                        <a href='" . esc_url( $home_url ) . "' style='color: {$brand_color}; text-decoration: none;'>" . esc_html( $home_url ) . "</a>
                    </td>
                </tr>";
        }

        $skipped_note = '';
        if ( $skipped_count > 0 ) {
            $skipped_note = "
                <p style='margin: 0 0 25px; color: #666D7A; font-size: 13px; text-align: center;'>
                    {$skipped_count} premium plugin" . ( $skipped_count === 1 ? '' : 's' ) . " without published wordpress.org checksums were skipped.
                </p>";
        }

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <div style='text-align: center; margin-bottom: 25px;'>
                    <div style='display: inline-block; background-color: #F6E0DD; color: #BF3B2E; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        Plugin Checksum Failed
                    </div>
                </div>

                <p style='margin-bottom: 25px;'>One or more plugin files differ from the checksums published by wordpress.org for the installed plugin version. This could indicate a compromised plugin or a tampered install.</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $site_name ) . "</td>
                        </tr>
                        {$site_url_html}
                        <tr>
                            <td width='120' style='color: #666D7A; font-size: 14px;'>Environment</td>
                            <td style='color: #15181D; font-weight: 600; text-align: right;'>{$environment_name}</td>
                        </tr>
                    </table>
                </div>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; overflow: hidden; margin-bottom: 25px;'>
                    <div style='padding: 12px 12px 8px; border-bottom: 2px solid #E3E7EE;'>
                        <strong style='font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Affected Files</strong>
                    </div>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        {$file_rows}
                    </table>
                </div>
                {$skipped_note}
            </div>
        ";

        self::send_email_with_layout(
            $admin_email,
            "Security Alert: Plugin checksum failed on {$site_name}",
            "Plugin Integrity Alert",
            $site_name,
            $content_html
        );
    }

    /* -------------------------------------------------------------------------
     *  MALWARE DETECTION ALERT (Admin Notify)
     * ------------------------------------------------------------------------- */
    /**
     * Turn a finding location into the label the email shows. File findings
     * show the file name; database findings ("db:post/115",
     * "db:option/widget_text", "db:user/login", "db:trigger/name") show
     * what kind of row it is.
     */
    static public function malware_location_label( $location ) {
        if ( strpos( $location, 'db:' ) !== 0 ) {
            return basename( $location );
        }
        $parts = explode( '/', substr( $location, 3 ), 2 );
        $kind  = $parts[0];
        $key   = $parts[1] ?? '';
        $names = [
            'post'           => 'Post',
            'comment'        => 'Comment',
            'option'         => 'Option',
            'user'           => 'User',
            'trigger'        => 'Trigger',
            'event'          => 'Event',
            'routine'        => 'Routine',
            'active_plugins' => 'Active plugin',
        ];
        return trim( ( $names[ $kind ] ?? ucfirst( $kind ) ) . ' ' . $key );
    }

    static public function send_malware_alert( $site_name, $environment_name, $home_url, $findings, $source = '' ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $admin_email = get_option( 'admin_email' );
        $database    = strpos( (string) $source, 'db-scan' ) === 0;
        foreach ( $findings as $f ) {
            if ( strpos( $f->filename ?? '', 'db:' ) === 0 ) {
                $database = true;
            }
        }
        $intro  = $database
            ? 'A database scan has found injected content in this site\'s database. Immediate investigation is recommended.'
            : 'A malware scan has detected suspicious files during the latest quicksave. Immediate investigation is recommended.';
        $badge  = 'Malware Detected';
        if ( $source === 'review' ) {
            $intro = 'The daily malware review examined this site\'s stored findings and confirmed a compromise. The description column holds the reviewer\'s reasoning. Immediate cleanup is recommended.';
            $badge = 'Compromise Confirmed';
        }
        $column = $database ? 'Location' : 'File';

        // Build findings table rows
        $finding_rows = '';
        foreach ( $findings as $f ) {
            $filename  = esc_html( self::malware_location_label( $f->filename ?? '' ) );
            $rel_path  = esc_html( $f->filename ?? '' );
            $sig_name  = esc_html( $f->signature_name ?? '' );
            $sig_desc  = esc_html( $f->signature_description ?? '' );

            $finding_rows .= "
                <tr>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; color: #15181D; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px;' title='{$rel_path}'>{$filename}</td>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; text-align: center;'>
                        <span style='display: inline-block; background-color: #F6E0DD; color: #BF3B2E; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 9999px;'>{$sig_name}</span>
                    </td>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; color: #565C66; font-size: 13px;'>{$sig_desc}</td>
                </tr>";
        }

        $site_url_html = '';
        if ( ! empty( $home_url ) ) {
            $site_url_html = "
                <tr>
                    <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>URL</td>
                    <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>
                        <a href='" . esc_url( $home_url ) . "' style='color: {$brand_color}; text-decoration: none;'>" . esc_html( $home_url ) . "</a>
                    </td>
                </tr>";
        }

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <div style='text-align: center; margin-bottom: 25px;'>
                    <div style='display: inline-block; background-color: #F6E0DD; color: #BF3B2E; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        {$badge}
                    </div>
                </div>

                <p style='margin-bottom: 25px;'>{$intro}</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $site_name ) . "</td>
                        </tr>
                        {$site_url_html}
                        <tr>
                            <td width='120' style='color: #666D7A; font-size: 14px;'>Environment</td>
                            <td style='color: #15181D; font-weight: 600; text-align: right;'>{$environment_name}</td>
                        </tr>
                    </table>
                </div>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; overflow: hidden; margin-bottom: 25px;'>
                    <div style='padding: 12px 12px 8px; border-bottom: 2px solid #E3E7EE;'>
                        <strong style='font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Findings</strong>
                    </div>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <th style='padding: 8px 12px; border-bottom: 2px solid #E3E7EE; text-align: left; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>{$column}</th>
                            <th style='padding: 8px 12px; border-bottom: 2px solid #E3E7EE; text-align: center; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Signature</th>
                            <th style='padding: 8px 12px; border-bottom: 2px solid #E3E7EE; text-align: left; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Description</th>
                        </tr>
                        {$finding_rows}
                    </table>
                </div>
            </div>
        ";

        self::send_email_with_layout(
            $admin_email,
            $source === 'review' ? "Security Alert: Compromise confirmed on {$site_name}" : "Security Alert: Malware detected on {$site_name}",
            "Malware Alert",
            $site_name,
            $content_html
        );
    }

    /**
     * The daily review's summary: every verdict recorded in one run, worst first.
     */
    static public function send_malware_review_digest( $rows, $counts ) {
        $admin_email = get_option( 'admin_email' );
        $colors      = [
            'compromise'  => [ '#F6E0DD', '#BF3B2E' ],
            'residue'     => [ '#FCEBD2', '#A65A00' ],
            'needs-human' => [ '#E5E7FA', '#3B3F9E' ],
            'benign'      => [ '#E1F1E5', '#1E6B3A' ],
        ];
        $finding_rows = '';
        foreach ( (array) $rows as $r ) {
            $c        = $colors[ $r->verdict ] ?? [ '#E3E7EE', '#565C66' ];
            $site     = esc_html( ( $r->site_name ?? ( 'site ' . $r->site_id ) ) . ( strtolower( (string) $r->environment ) === 'production' ? '' : ' (' . $r->environment . ')' ) );
            $location = esc_html( self::malware_location_label( $r->path ) );
            $reason   = esc_html( mb_strimwidth( (string) $r->verdict_reason, 0, 240, '…' ) );
            $finding_rows .= "
                <tr>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; color: #15181D; font-size: 13px; font-weight: 600;'>{$site}</td>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; color: #15181D; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px;' title='" . esc_attr( $r->path ) . "'>{$location}<br><span style='color: #A3ACB9; font-family: inherit;'>" . esc_html( $r->signature_id ) . "</span></td>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; text-align: center; white-space: nowrap;'>
                        <span style='display: inline-block; background-color: {$c[0]}; color: {$c[1]}; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 9999px;'>" . esc_html( $r->verdict ) . "</span>
                    </td>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; color: #565C66; font-size: 13px;'>{$reason}</td>
                </tr>";
        }
        $summary = [];
        foreach ( [ 'compromise', 'residue', 'needs-human', 'benign' ] as $v ) {
            if ( ! empty( $counts[ $v ] ) ) {
                $summary[] = "{$counts[ $v ]} {$v}";
            }
        }
        $reviewed = (int) ( $counts['compromise'] ?? 0 ) + (int) ( $counts['residue'] ?? 0 ) + (int) ( $counts['needs-human'] ?? 0 ) + (int) ( $counts['benign'] ?? 0 );
        $headline = $summary ? implode( ', ', $summary ) : 'nothing reviewed';
        $intro    = $reviewed
            ? "The daily malware review classified {$reviewed} stored finding(s): {$headline}. Compromises were emailed separately as they were confirmed; residue and needs-human findings stay open for a person, and benign findings were resolved."
            : 'The daily malware review ran and found nothing waiting for a verdict.';
        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <p style='margin-bottom: 25px;'>{$intro}</p>
                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; overflow: hidden; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <th style='padding: 8px 12px; border-bottom: 2px solid #E3E7EE; text-align: left; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Site</th>
                            <th style='padding: 8px 12px; border-bottom: 2px solid #E3E7EE; text-align: left; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Location</th>
                            <th style='padding: 8px 12px; border-bottom: 2px solid #E3E7EE; text-align: center; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Verdict</th>
                            <th style='padding: 8px 12px; border-bottom: 2px solid #E3E7EE; text-align: left; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Reason</th>
                        </tr>
                        {$finding_rows}
                    </table>
                </div>
            </div>
        ";
        self::send_email_with_layout(
            $admin_email,
            "Malware review: {$headline}",
            'Malware Review',
            date( 'F j, Y' ),
            $content_html
        );
    }

    static public function send_capture_alert( $site_name, $environment_name, $home_url, $findings ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $admin_email = get_option( 'admin_email' );

        // Build findings table rows
        $finding_rows = '';
        foreach ( $findings as $f ) {
            $page     = esc_html( $f->page ?? '/' );
            $label    = esc_html( $f->label ?? '' );
            $severity = $f->severity ?? 'warning';
            $sig_name = esc_html( $f->sig_name ?? '' );

            // Severity badge colors
            if ( $severity === 'critical' || $severity === 'high' ) {
                $badge_bg    = '#F6E0DD';
                $badge_color = '#BF3B2E';
            } else {
                $badge_bg    = '#F7EFDB';
                $badge_color = '#B0761B';
            }

            $severity_html = esc_html( $severity );
            $sig_html      = ! empty( $sig_name ) ? "<br><span style='font-size: 11px; color: #666D7A;'>{$sig_name}</span>" : '';

            $finding_rows .= "
                <tr>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; color: #15181D; font-size: 13px;'>{$page}</td>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; text-align: center;'>
                        <span style='display: inline-block; background-color: {$badge_bg}; color: {$badge_color}; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 9999px;'>{$severity_html}</span>
                    </td>
                    <td style='padding: 8px 12px; border-bottom: 1px solid #E3E7EE; color: #565C66; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px;'>{$label}{$sig_html}</td>
                </tr>";
        }

        $site_url_html = '';
        if ( ! empty( $home_url ) ) {
            $site_url_html = "
                <tr>
                    <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>URL</td>
                    <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>
                        <a href='" . esc_url( $home_url ) . "' style='color: {$brand_color}; text-decoration: none;'>" . esc_html( $home_url ) . "</a>
                    </td>
                </tr>";
        }

        $finding_count = count( $findings );
        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <div style='text-align: center; margin-bottom: 25px;'>
                    <div style='display: inline-block; background-color: #F7EFDB; color: #B0761B; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        Injection Detected
                    </div>
                </div>

                <p style='margin-bottom: 25px;'>A capture check detected {$finding_count} new script(s) or stylesheet(s) injected since the last capture. Investigation is recommended.</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $site_name ) . "</td>
                        </tr>
                        {$site_url_html}
                        <tr>
                            <td width='120' style='color: #666D7A; font-size: 14px;'>Environment</td>
                            <td style='color: #15181D; font-weight: 600; text-align: right;'>{$environment_name}</td>
                        </tr>
                    </table>
                </div>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; overflow: hidden; margin-bottom: 25px;'>
                    <div style='padding: 12px 12px 8px; border-bottom: 2px solid #E3E7EE;'>
                        <strong style='font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Findings</strong>
                    </div>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <th style='padding: 8px 12px; border-bottom: 2px solid #E3E7EE; text-align: left; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Page</th>
                            <th style='padding: 8px 12px; border-bottom: 2px solid #E3E7EE; text-align: center; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Severity</th>
                            <th style='padding: 8px 12px; border-bottom: 2px solid #E3E7EE; text-align: left; font-size: 11px; text-transform: uppercase; color: #A3ACB9; letter-spacing: 0.05em;'>Element</th>
                        </tr>
                        {$finding_rows}
                    </table>
                </div>
            </div>
        ";

        self::send_email_with_layout(
            $admin_email,
            "Security Alert: Injection detected on {$site_name}",
            "Capture Alert",
            $site_name,
            $content_html
        );
    }

    static public function send_default_role_alert( $site_name, $environment_name, $home_url, $default_role ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $admin_email = get_option( 'admin_email' );

        $site_url_html = '';
        if ( ! empty( $home_url ) ) {
            $site_url_html = "
                <tr>
                    <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>URL</td>
                    <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>
                        <a href='" . esc_url( $home_url ) . "' style='color: {$brand_color}; text-decoration: none;'>" . esc_html( $home_url ) . "</a>
                    </td>
                </tr>";
        }

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <div style='text-align: center; margin-bottom: 25px;'>
                    <div style='display: inline-block; background-color: #F6E0DD; color: #BF3B2E; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        Default Role: Administrator
                    </div>
                </div>

                <p style='margin-bottom: 25px;'>The default new user role for this site is set to <strong>Administrator</strong>. This is a serious security risk — anyone who registers will have full admin access.</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $site_name ) . "</td>
                        </tr>
                        {$site_url_html}
                        <tr>
                            <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Environment</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>{$environment_name}</td>
                        </tr>
                        <tr>
                            <td width='120' style='color: #666D7A; font-size: 14px;'>Default Role</td>
                            <td style='color: #BF3B2E; font-weight: 600; text-align: right;'>" . esc_html( ucfirst( $default_role ) ) . "</td>
                        </tr>
                    </table>
                </div>
            </div>
        ";

        self::send_email_with_layout(
            $admin_email,
            "Security Alert: Default role set to Administrator on {$site_name}",
            "Default Role Alert",
            $site_name,
            $content_html
        );
    }

    static public function send_registration_role_alert( $site_name, $environment_name, $home_url, $default_role ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $admin_email = get_option( 'admin_email' );

        $site_url_html = '';
        if ( ! empty( $home_url ) ) {
            $site_url_html = "
                <tr>
                    <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>URL</td>
                    <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>
                        <a href='" . esc_url( $home_url ) . "' style='color: {$brand_color}; text-decoration: none;'>" . esc_html( $home_url ) . "</a>
                    </td>
                </tr>";
        }

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <div style='text-align: center; margin-bottom: 25px;'>
                    <div style='display: inline-block; background-color: #F7EFDB; color: #B0761B; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        Open Registration + Elevated Role
                    </div>
                </div>

                <p style='margin-bottom: 25px;'>This site has open registration enabled with the default new user role set to <strong>" . esc_html( ucfirst( $default_role ) ) . "</strong>. Anyone can register and receive elevated privileges.</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Site</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $site_name ) . "</td>
                        </tr>
                        {$site_url_html}
                        <tr>
                            <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Environment</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>{$environment_name}</td>
                        </tr>
                        <tr>
                            <td width='120' style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Registration</td>
                            <td style='padding-bottom: 10px; color: #C05C24; font-weight: 600; text-align: right;'>Open</td>
                        </tr>
                        <tr>
                            <td width='120' style='color: #666D7A; font-size: 14px;'>Default Role</td>
                            <td style='color: #C05C24; font-weight: 600; text-align: right;'>" . esc_html( ucfirst( $default_role ) ) . "</td>
                        </tr>
                    </table>
                </div>
            </div>
        ";

        self::send_email_with_layout(
            $admin_email,
            "Security Alert: Open registration with elevated role on {$site_name}",
            "Registration Role Alert",
            $site_name,
            $content_html
        );
    }

    static public function send_missing_billing_user_alert( $account_id, $account_name ) {
        $config      = Configurations::get();
        $brand_color = $config->colors->primary ?? '#123E8C';
        $admin_email = get_option( 'admin_email' );
        $admin_url   = admin_url();

        $content_html = "
            <div style='text-align: left; font-size: 16px; line-height: 1.6; color: #565C66;'>
                <div style='text-align: center; margin-bottom: 25px;'>
                    <div style='display: inline-block; background-color: #F7EFDB; color: #B0761B; font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;'>
                        Renewal Skipped
                    </div>
                </div>

                <p style='margin-bottom: 25px;'>A renewal order could not be generated because the account has no valid billing contact. Please assign a billing contact or close the account.</p>

                <div style='background-color: #ffffff; border: 1px solid #E3E7EE; border-radius: 6px; padding: 20px; margin-bottom: 25px;'>
                    <table width='100%' cellpadding='0' cellspacing='0'>
                        <tr>
                            <td style='padding-bottom: 10px; color: #666D7A; font-size: 14px;'>Account</td>
                            <td style='padding-bottom: 10px; color: #15181D; font-weight: 600; text-align: right;'>" . esc_html( $account_name ) . "</td>
                        </tr>
                        <tr>
                            <td style='color: #666D7A; font-size: 14px;'>Account ID</td>
                            <td style='color: #15181D; font-weight: 600; text-align: right;'>{$account_id}</td>
                        </tr>
                    </table>
                </div>
            </div>
        ";

        self::send_email_with_layout(
            $admin_email,
            "Billing Alert: Renewal skipped for {$account_name} — no billing contact",
            "Billing Alert",
            $account_name,
            $content_html
        );
    }

}