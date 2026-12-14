<?php 

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Accounts extends DB {

	static $primary_key = 'account_id';

	protected $accounts = [];

    public function __construct( $accounts = [] ) {
        $user        = new User;
        $account_ids = $user->accounts();

        // Bail if not assigned a role
        if ( ! $user->has_known_role() ) {
            return 'Error: Please log in.';
        }

        // Administrators return all accounts
        if ( $user->is_admin() ) {
            $this->accounts = self::select( "account_id");
            return;
        }

        // Bail if no accounts set.
        if ( ! is_array( $account_ids ) ) {
            return;
        }

        $this->accounts = $account_ids;
        return;
        
    }

	public function list() {
        $accounts        = [];
        $is_admin        = ( new User )->is_admin();
        $current_user_id = get_current_user_id();
        foreach ( $this->accounts as $account_id ) {
            $account  = self::get( $account_id );
            $defaults = json_decode( $account->defaults );
            $plan     = json_decode( $account->plan );
            $plan_name = isset( $plan->name ) ? $plan->name : '';

            $result = (object) [
                'account_id'      => $account->account_id,
                'billing_user_id' => (int) $account->billing_user_id,
                'name'            => html_entity_decode( $account->name ),
                'defaults'        => json_decode( $account->defaults ),
                'metrics'         => json_decode( $account->metrics ),
                'plan_name'       => $plan_name,
                'filtered'        => true
            ];
            // Invoice status is owner material — strip it for members who are
            // not the account's billing user (admins keep it fleet-wide).
            if ( ! $is_admin && (int) $account->billing_user_id !== $current_user_id
                && is_object( $result->metrics ) && isset( $result->metrics->outstanding_invoices ) ) {
                unset( $result->metrics->outstanding_invoices );
            }
            if ( $result->defaults->users == "" ) {
                $result->defaults->users = [];
            }
            if ( $result->defaults->recipes == "" ) {
                $result->defaults->recipes = [];
            }
            $accounts[] = $result;
        }
        usort($accounts, function($a, $b) { return strcmp( strtolower($a->name), strtolower($b->name) ); });
        return $accounts;
    }

    public function update_plan( $new_plan, $account_id ) {
        $account        = self::get( $account_id );
        $plan           = empty( $account->plan ) ? (object) [] : json_decode( $account->plan );
        $new_plan       = (object) $new_plan;
        $total          = empty( $plan->price ) || is_array( $plan->price ) ? 0 : (float) $plan->price;
        $configurations = ( new Configurations )->get();

        if ( ! empty( $plan->addons ) && is_array( $plan->addons ) && count( $plan->addons ) > 0 ) {
            foreach( $plan->addons as $addon ) {
                $total = $total + (float) $addon->price;
            }
        }

        // Calculate credit or charge for paid plans when interval changes.
        if ( ! empty( $plan->status ) && $plan->status == "active" && $plan->interval != $new_plan->interval ) {
            $now              = new \DateTime();
            $next_renewal     = new \DateTime( $plan->next_renewal );
            $remaining_time   = $now->diff( $next_renewal );
            $remaining_days   = $remaining_time->format('%a');
            $per_month_total  = $total / $plan->interval;
            $remaining_credit = ( $remaining_days / 30 ) * $per_month_total;
            if ( $remaining_credit > 0 ) {
                $plan->credit = $plan->credit + $remaining_credit;
            }
            if ( $remaining_credit < 0 ) {
                $plan->charge = $plan->charge + $remaining_credit;
            }
        }

        if ( empty( $plan->status ) ) {
            $plan->status = "pending";
        }
        
        // If the plan name is the same but the interval changed, recalculate the price.
        if ( ! empty( $plan->name ) && $plan->name == $new_plan->name && ! empty( $plan->interval ) && $plan->interval != $new_plan->interval ) {
            // Find the original plan from configurations to get its base price and interval
            $original_plan = null;
            foreach ( $configurations->hosting_plans as $hosting_plan ) {
                if ( $hosting_plan->name == $new_plan->name ) {
                    $original_plan = $hosting_plan;
                    break;
                }
            }

            if ( $original_plan ) {
                // Calculate the price per month from the original plan's defaults
                $unit_price = $original_plan->price / $original_plan->interval;
                // Set the new price based on the new interval
                $plan->price = $unit_price * $new_plan->interval;
            } else {
                // Fallback for custom plans or if template not found
                $plan->price = ( $new_plan->price === "" ) ? "" : $new_plan->price;
            }
        } else {
            // This is the original logic, which works for changing plan types.
            $plan->price = ( $new_plan->price === "" ) ? "" : $new_plan->price;
        }

        $plan->name              = empty( $new_plan->name ) ? "" : $new_plan->name;
        $plan->billing_mode      = empty( $new_plan->billing_mode ) ? "standard" : $new_plan->billing_mode;
        $plan->addons            = empty( $new_plan->addons ) ? "" : $new_plan->addons;
        $plan->credits           = empty( $new_plan->credits ) ? "" : $new_plan->credits;
        $plan->charges           = empty( $new_plan->charges ) ? "" : $new_plan->charges;
        $plan->limits            = empty( $new_plan->limits ) ? "" : $new_plan->limits;
        $plan->auto_pay          = empty( $new_plan->auto_pay ) ? "" : $new_plan->auto_pay;
        $plan->auto_switch       = empty( $new_plan->auto_switch ) ? "" : $new_plan->auto_switch;
        $plan->interval          = empty( $new_plan->interval ) ? "" : $new_plan->interval;
        $plan->next_renewal      = empty( $new_plan->next_renewal ) ? "" : $new_plan->next_renewal;
        $plan->billing_user_id   = empty( $new_plan->billing_user_id ) ? "" : (string) $new_plan->billing_user_id;
        $plan->additional_emails = empty( $new_plan->additional_emails ) ? "" : $new_plan->additional_emails;

        self::update( [ "plan" => json_encode( $plan ) ], [ "account_id" => $account_id ] );

        if ( $plan->auto_switch == "true" ) {
            ( new Account( $account_id, true ) )->auto_switch_plan();
        }
    }

    public static function auto_switch_plans() {
        $accounts = self::with_renewals();
        foreach ( $accounts as $account ) {
            $plan = json_decode( $account->plan );
            if ( empty( $plan->next_renewal ) ) {
                continue;
            }
            if ( ! empty( $plan->auto_switch ) && $plan->auto_switch == "true" ) {
                ( new Account( $account->account_id, true ) )->auto_switch_plan();
                $check_plan = json_decode( self::get( $account->account_id )->plan );
                if ( $plan->name != $check_plan->name ) {
                    echo "Auto switched plan for {$account->name} from {$plan->name} to {$check_plan->name}\n";
                }
            }
        }
    }

    public static function process_renewals() {
        $accounts = self::with_renewals();
        $now      = strtotime( "now" );
        foreach ( $accounts as $account ) {
            $plan         = json_decode( $account->plan );
            if ( empty( $plan->next_renewal ) ) {
                continue;
            }
            $next_renewal = strtotime ( $plan->next_renewal );
            if ( ! empty( $next_renewal ) && $next_renewal < $now ) {
                echo "Processing renewal for {$account->name} as it's past {$plan->next_renewal}\n";

                // Generate the renewal order (and attempt auto-pay). Any exception here
                // must NOT prevent next_renewal from advancing — otherwise the hourly cron
                // re-generates a fresh order and re-attempts payment every hour, billing
                // the customer repeatedly. Isolate failures per-account so one bad account
                // can't abort renewals for everyone else in the batch.
                $generated_ok = false;
                try {
                    ( new Account( $account->account_id, true ) )->generate_order();
                    $generated_ok = true;
                } catch ( \Throwable $e ) {
                    error_log( "CaptainCore renewal: generate_order() failed for account {$account->account_id} ({$account->name}): " . $e->getMessage() );
                }

                // Advance next_renewal regardless of payment outcome. A declined card
                // leaves the order as failed/pending for the customer to pay manually;
                // it should not trigger another renewal cycle next hour. Only clear
                // charges/credits when generate_order() finished so a crash cannot
                // silently erase a customer's remaining credit balance.
                try {
                    $plan = json_decode( ( new Accounts )->get( $account->account_id )->plan );
                    $plan->next_renewal = date("Y-m-d H:i:s", strtotime( "+{$plan->interval} month", $next_renewal ) );
                    if ( $generated_ok ) {
                        unset( $plan->charges );
                        unset( $plan->credits );
                        if ( ! empty( $plan->over_payment ) ) {
                            $plan->credits = [
                                (object) [
                                    "name"     => "Previous credits",
                                    "quantity" => "1",
                                    "price"    => $plan->over_payment
                                ]
                            ];
                            unset( $plan->over_payment );
                        }
                    }
                    echo "Next renewal in {$plan->interval} months will be {$plan->next_renewal}\n";
                    self::update( [ "plan" => json_encode( $plan ) ], [ "account_id" => $account->account_id ] );
                } catch ( \Throwable $e ) {
                    error_log( "CaptainCore renewal: failed to advance next_renewal for account {$account->account_id} ({$account->name}): " . $e->getMessage() );
                }
            }
        }
    }

    public static function process_outstanding_notifications() {
        $accounts = self::with_renewals();
        foreach ( $accounts as $account ) {
            $orders = wc_get_orders( [
                'limit'        => -1,
                'meta_key'     => 'captaincore_account_id',
                'meta_value'   => $account->account_id,
                'orderby'      => 'date',
                'order'        => 'DESC',
                'status'       => [ 'wc-pending', 'failed' ],
                'date_created' => '<' . strtotime('-30 days')
            ] );
            if ( count( $orders ) == 0 ) {
                continue;
            }
            // Processing outstanding notifications for account
            ( new Account( $account->account_id, true ) )->outstanding_notify();
        }
    }

    public function account_ids() {
        return $this->accounts;
    }

    /**
     * Check for on-hold orders with pending ACH payments and update their status.
     * ACH payments typically take 4-5 business days to complete.
     */
    public static function process_pending_ach_payments() {
        // Find all on-hold orders that have a Stripe intent ID (indicating ACH payment)
        $orders = wc_get_orders( [
            'limit'      => -1,
            'status'     => 'on-hold',
            'meta_query' => [
                [
                    'key'     => '_stripe_intent_id',
                    'compare' => 'EXISTS',
                ],
            ],
        ] );

        if ( empty( $orders ) ) {
            return;
        }

        foreach ( $orders as $order ) {
            $intent_id = $order->get_meta( '_stripe_intent_id' );
            if ( empty( $intent_id ) ) {
                continue;
            }

            // Skip if not a PaymentIntent (could be a SetupIntent or other)
            if ( strpos( $intent_id, 'pi_' ) !== 0 ) {
                continue;
            }

            try {
                // Retrieve the PaymentIntent from Stripe
                $intent = \WC_Stripe_API::request( [], "payment_intents/{$intent_id}", 'GET' );

                if ( ! empty( $intent->error ) ) {
                    \WC_Stripe_Logger::log( "ACH status check error for order #{$order->get_id()}: " . $intent->error->message );
                    continue;
                }

                // Check the payment intent status
                switch ( $intent->status ) {
                    case 'succeeded':
                        // Payment completed successfully
                        $order->add_order_note( sprintf( 
                            'ACH payment completed successfully (PaymentIntent: %s).', 
                            $intent_id 
                        ) );
                        $order->update_status( 'completed', 'ACH payment cleared.' );
                        break;

                    case 'canceled':
                        // Payment was canceled
                        $order->add_order_note( sprintf( 
                            'ACH payment was canceled (PaymentIntent: %s).', 
                            $intent_id 
                        ) );
                        $order->update_status( 'failed', 'ACH payment canceled.' );
                        break;

                    case 'requires_payment_method':
                        // Payment failed (e.g., insufficient funds, account closed)
                        $failure_message = $intent->last_payment_error->message ?? 'Unknown error';
                        $order->add_order_note( sprintf( 
                            'ACH payment failed: %s (PaymentIntent: %s).', 
                            $failure_message,
                            $intent_id 
                        ) );
                        $order->update_status( 'failed', 'ACH payment failed: ' . $failure_message );
                        break;

                    case 'processing':
                        // Still processing - no action needed
                        // ACH payments can take 4-5 business days
                        break;

                    default:
                        // Log unexpected status for debugging
                        \WC_Stripe_Logger::log( sprintf(
                            "Unexpected PaymentIntent status '%s' for order #%d (Intent: %s)",
                            $intent->status,
                            $order->get_id(),
                            $intent_id
                        ) );
                        break;
                }

            } catch ( \Exception $e ) {
                \WC_Stripe_Logger::log( "ACH status check exception for order #{$order->get_id()}: " . $e->getMessage() );
            }
        }
    }

}