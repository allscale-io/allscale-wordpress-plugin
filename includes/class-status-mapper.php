<?php
/**
 * Apply an AllScale status to a WooCommerce order.
 *
 * One decision table, shared between the webhook handler and the return-URL
 * fallback so both paths produce identical behavior.
 *
 * The mapper short-circuits on already-final orders and on identical
 * status transitions to avoid duplicate notes.
 *
 * @package Allscale\Checkout
 */

namespace Allscale\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Status_Mapper {

	const META_INTENT_ID            = '_allscale_intent_id';
	const META_CHECKOUT_URL         = '_allscale_checkout_url';
	const META_INTENT_AMOUNT_CENTS  = '_allscale_intent_amount_cents';
	// Currency enum the current intent was requested in; 0 = stable-coin pricing.
	// Absent on intents created before 1.0.2.
	const META_INTENT_CURRENCY      = '_allscale_intent_currency';
	const META_SETTLED_INTENT_ID    = '_allscale_settled_intent_id';
	const META_DUPLICATE_PAYMENT    = '_allscale_duplicate_payment_intent_id';
	const META_LATE_PAYMENT         = '_allscale_late_payment_intent_id';
	const META_PROCESSED_WEBHOOK_ID = '_allscale_processed_webhook_id';
	// Non-unique meta, one row per intent whose CONFIRMED status arrived
	// without a paid amount. While any row exists, failure/cancel events must
	// not cancel the order (funds may have arrived); a later CONFIRMED that
	// carries the amount clears only that intent's row.
	const META_UNVERIFIED_CONFIRMATION = '_allscale_unverified_confirmation';
	// Non-unique meta: one row per superseded intent. When the customer
	// re-enters process_payment (double-click, pay-for-order retry) a fresh
	// intent replaces META_INTENT_ID, but the old one is still live on the
	// AllScale side and can still be paid. Keeping every prior id lets the
	// webhook and the thank-you fallback recognise that payment instead of
	// dropping it as "no order matches".
	const META_PRIOR_INTENT_ID      = '_allscale_prior_intent_id';
	const META_TX_HASH              = '_allscale_tx_hash';
	const META_STATUS               = '_allscale_status';
	const META_PAYMENT_METHOD_TYPE  = '_allscale_payment_method_type';
	const META_CHAIN_ID             = '_allscale_chain_id';
	const META_ACTUAL_PAID_AMOUNT   = '_allscale_actual_paid_amount';
	const META_SERVICE_FEE_AMOUNT   = '_allscale_service_fee_amount';
	const META_NET_INCOME_AMOUNT    = '_allscale_net_income_amount';
	const META_COIN_SYMBOL          = '_allscale_coin_symbol';
	const META_AMOUNT_COINS         = '_allscale_amount_coins';

	/**
	 * Apply a status change to the order.
	 *
	 * @param \WC_Order $order   The order.
	 * @param int       $status  AllScale status integer.
	 * @param array     $context Extra fields from the webhook payload or details endpoint.
	 *                           Keys: intent_id, tx_hash, paid_cents, currency (enum or null), payment_method_type, chain_id,
	 *                           actual_paid_amount, service_fee_amount, net_income_amount,
	 *                           coin_symbol, amount_coins, source ('webhook'|'return_url').
	 * @param Logger    $logger  Logger.
	 */
	public static function apply( \WC_Order $order, $status, array $context, Logger $logger ) {
		$status = (int) $status;
		$incoming_intent_id = isset( $context['intent_id'] ) ? (string) $context['intent_id'] : '';
		$current_status = $order->get_status();

		// Never auto-fulfil an order whose stock has already been restored, but
		// do not lose a real payment that confirms after WooCommerce cancelled it.
		if ( $status === Status_Codes::CONFIRMED && $current_status === 'cancelled' ) {
			self::record_late_payment( $order, $incoming_intent_id, $context, $logger );
			return;
		}

		// A second confirmed intent means funds arrived twice. Never run payment
		// completion again, but persist an explicit reconciliation signal instead
		// of silently discarding the later settlement as "already paid".
		if ( $status === Status_Codes::CONFIRMED && $order->is_paid() ) {
			self::record_duplicate_payment( $order, $incoming_intent_id, $context, $logger );
			return;
		}

		// Don't touch terminally-finished orders.
		// `cancelled` is included: if an order was auto-cancelled by WC's
		// "Hold stock" timeout and AllScale later confirms a payment, we don't
		// want to re-process — stock was already restored, and the merchant
		// must intervene manually.
		if ( in_array( $current_status, array( 'completed', 'refunded', 'cancelled' ), true ) ) {
			$logger->info(
				'Skipping AllScale status update on terminal order',
				array(
					'order_id'       => $order->get_id(),
					'current_status' => $current_status,
					'incoming'       => $status,
				)
			);
			return;
		}

		// Reject stale failure events before persisting anything: otherwise
		// _allscale_status would read as a failure on an order we deliberately
		// keep paid or held, and the thank-you page would stop polling.
		if ( Status_Codes::is_failure( $status ) && self::guard_paid_order( $order, $status, $logger ) ) {
			return;
		}

		// Persist the rich metadata before we mutate status, so the order detail
		// box always reflects the latest data even if the status branch is a no-op.
		self::persist_meta( $order, $status, $context );

		$tx_hash = isset( $context['tx_hash'] ) ? (string) $context['tx_hash'] : '';
		$source  = isset( $context['source'] ) ? (string) $context['source'] : 'unknown';

		$logger->info(
			'Applying AllScale status to order',
			array(
				'order_id' => $order->get_id(),
				'status'   => $status,
				'source'   => $source,
				'tx_hash'  => $tx_hash,
			)
		);

		switch ( $status ) {
			case Status_Codes::CREATED:
				$order->add_order_note(
					__( 'AllScale: checkout intent created.', 'allscale-checkout' )
				);
				$order->save();
				return;

			case Status_Codes::PAYING:
				$order->add_order_note(
					__( 'AllScale: customer is on the checkout page.', 'allscale-checkout' )
				);
				$order->save();
				return;

			case Status_Codes::TEMP_WALLET_RECEIVED:
				$order->add_order_note(
					__( 'AllScale: deposit wallet assigned for the payment.', 'allscale-checkout' )
				);
				$order->save();
				return;

			case Status_Codes::PENDING_MANUAL_OPERATION:
				if ( $current_status !== 'on-hold' ) {
					$order->update_status(
						'on-hold',
						__( 'AllScale: pending manual review.', 'allscale-checkout' )
					);
				}
				return;

			case Status_Codes::SEND_BACK:
				$order->add_order_note(
					__( 'AllScale: refund in progress on the AllScale side.', 'allscale-checkout' )
				);
				$order->save();
				return;

			case Status_Codes::ON_CHAIN:
				$order->add_order_note(
					__( 'AllScale: transaction detected on-chain, awaiting confirmation.', 'allscale-checkout' )
				);
				$order->save();
				return;

			case Status_Codes::CONFIRMED:
				self::handle_confirmed( $order, $context, $tx_hash, $logger );
				return;

			case Status_Codes::FAILED:
				if ( $current_status !== 'failed' ) {
					$order->update_status(
						'failed',
						__( 'AllScale: payment failed.', 'allscale-checkout' )
					);
				}
				return;

			case Status_Codes::REJECTED:
				if ( $current_status !== 'failed' ) {
					$order->update_status(
						'failed',
						__( 'AllScale: payment rejected by compliance check (KYT).', 'allscale-checkout' )
					);
				}
				return;

			case Status_Codes::UNDERPAID:
				if ( $current_status !== 'on-hold' ) {
					$paid_cents = isset( $context['paid_cents'] ) ? (int) $context['paid_cents'] : 0;
					$order->update_status(
						'on-hold',
						sprintf(
							/* translators: %d is the amount received, in cents */
							__( 'AllScale: payment underpaid. Received %d cents.', 'allscale-checkout' ),
							$paid_cents
						)
					);
				}
				return;

			case Status_Codes::CANCELED:
				if ( $current_status !== 'cancelled' ) {
					$order->update_status(
						'cancelled',
						__( 'AllScale: payment canceled by the customer.', 'allscale-checkout' )
					);
				}
				return;

			case Status_Codes::TIMEOUT:
				if ( $current_status !== 'cancelled' ) {
					$order->update_status(
						'cancelled',
						__( 'AllScale: payment intent timed out without a transaction.', 'allscale-checkout' )
					);
				}
				return;

			default:
				$logger->warning(
					'Unmapped AllScale status; ignoring',
					array(
						'order_id' => $order->get_id(),
						'status'   => $status,
					)
				);
				return;
		}
	}

	/**
	 * Confirmed path — verify amount, complete the order.
	 */
	private static function handle_confirmed( \WC_Order $order, array $context, $tx_hash, Logger $logger ) {
		if ( $order->is_paid() ) {
			$logger->debug( 'Order already paid; skipping payment_complete', array( 'order_id' => $order->get_id() ) );
			return;
		}

		$expected_cents = (int) round( (float) $order->get_total() * 100 );
		$paid_cents     = isset( $context['paid_cents'] ) ? (int) $context['paid_cents'] : 0;

		// Never complete a payment whose amount cannot be checked. The webhook
		// handler already tried the intent details endpoint; if the amount is
		// still missing, hold the order for the merchant instead of trusting the
		// status alone.
		if ( $paid_cents <= 0 ) {
			$marker = self::unverified_marker( $context );
			if ( ! in_array( $marker, self::unverified_confirmations( $order ), true ) ) {
				$order->add_meta_data( self::META_UNVERIFIED_CONFIRMATION, $marker, false );
			}
			$order->update_meta_data( self::META_STATUS, Status_Codes::PENDING_MANUAL_OPERATION );
			$order->update_status(
				'on-hold',
				__( 'AllScale: payment reported as confirmed, but no paid amount was provided. Verify the payment in your AllScale dashboard before fulfilling.', 'allscale-checkout' )
			);
			$logger->warning(
				'CONFIRMED status without a paid amount; order placed on hold',
				array(
					'order_id'  => $order->get_id(),
					'intent_id' => isset( $context['intent_id'] ) ? (string) $context['intent_id'] : '',
				)
			);
			return;
		}

		// Cents are only comparable in the same currency. Funds did arrive, so
		// hold the order, and mark the intent so that neither a stale failure
		// event nor a repeat of this event changes or re-notes it.
		$currency = isset( $context['currency'] ) ? (int) $context['currency'] : null;
		if ( ! self::currency_matches( $order, $currency ) ) {
			$marker = self::unverified_marker( $context );
			$is_new = ! in_array( $marker, self::unverified_confirmations( $order ), true );
			if ( $is_new ) {
				$order->add_meta_data( self::META_UNVERIFIED_CONFIRMATION, $marker, false );
			}
			$order->update_meta_data( self::META_STATUS, Status_Codes::PENDING_MANUAL_OPERATION );
			// WooCommerce drops the update_status() note when the status does not
			// change, so the note is added on its own.
			if ( $is_new ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: order currency code, 2: AllScale currency number of the payment */
						__( 'AllScale: payment currency mismatch. The order is in %1$s, but the payment was priced in another currency (AllScale currency code %2$d). Verify the payment in your AllScale dashboard before fulfilling.', 'allscale-checkout' ),
						$order->get_currency( 'edit' ),
						$currency
					)
				);
			}
			$order->update_status( 'on-hold' );
			$logger->warning(
				'CONFIRMED payment in a different currency; order placed on hold',
				array(
					'order_id'       => $order->get_id(),
					'intent_id'      => isset( $context['intent_id'] ) ? (string) $context['intent_id'] : '',
					'order_currency' => $order->get_currency( 'edit' ),
					'currency'       => $currency,
				)
			);
			return;
		}

		// This intent's amount is now known, so its own unverified confirmation
		// (if any) is resolved by the outcome below. Other intents keep theirs.
		$marker = self::unverified_marker( $context );
		if ( in_array( $marker, self::unverified_confirmations( $order ), true ) ) {
			$order->delete_meta_data_value( self::META_UNVERIFIED_CONFIRMATION, $marker );
		}

		if ( $paid_cents < $expected_cents ) {
			// persist_meta() already stamped META_STATUS = CONFIRMED before we
			// got here, and the thank-you block / order meta box render from
			// that meta. Left as-is, an underpaying customer sees "Payment
			// confirmed" while the order sits on-hold. Record the outcome we
			// actually applied. If another intent's confirmation is still
			// awaiting its amount, keep the order shown as pending review so the
			// thank-you page keeps polling; this underpayment is recorded in the
			// order note below.
			$order->update_meta_data(
				self::META_STATUS,
				array() !== self::unverified_confirmations( $order )
					? Status_Codes::PENDING_MANUAL_OPERATION
					: Status_Codes::UNDERPAID
			);
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: expected cents, 2: received cents */
					__( 'AllScale: payment amount mismatch. Expected %1$d cents, received %2$d cents.', 'allscale-checkout' ),
					$expected_cents,
					$paid_cents
				)
			);
			return;
		}

		$intent_id = isset( $context['intent_id'] ) ? (string) $context['intent_id'] : '';
		if ( $intent_id !== '' ) {
			$order->update_meta_data( self::META_SETTLED_INTENT_ID, $intent_id );
			$order->save();
		}

		$order->payment_complete( (string) $tx_hash );
		$order->add_order_note(
			$tx_hash
				? sprintf(
					/* translators: %s is the on-chain transaction hash */
					__( 'AllScale payment confirmed. Tx: %s', 'allscale-checkout' ),
					$tx_hash
				)
				: __( 'AllScale payment confirmed.', 'allscale-checkout' )
		);
	}

	/**
	 * Record a second confirmed intent on an order that is already paid.
	 *
	 * @param \WC_Order $order              Paid order.
	 * @param string    $incoming_intent_id Incoming intent id.
	 * @param array     $context            Payment context.
	 * @param Logger    $logger             Logger.
	 */
	private static function record_duplicate_payment( \WC_Order $order, $incoming_intent_id, array $context, Logger $logger ) {
		$settled_intent_id = (string) $order->get_meta( self::META_SETTLED_INTENT_ID );
		$existing_tx_hash  = (string) $order->get_meta( self::META_TX_HASH );
		$incoming_tx_hash  = isset( $context['tx_hash'] ) ? (string) $context['tx_hash'] : '';

		$is_same_intent = $incoming_intent_id !== '' && $settled_intent_id !== '' && $incoming_intent_id === $settled_intent_id;
		$is_same_tx     = $incoming_tx_hash !== '' && $existing_tx_hash !== '' && $incoming_tx_hash === $existing_tx_hash;
		if ( $is_same_intent || $is_same_tx ) {
			$logger->debug( 'Order already paid; duplicate confirmation ignored', array( 'order_id' => $order->get_id() ) );
			return;
		}

		// Older orders may not have META_SETTLED_INTENT_ID. If neither identifier
		// can prove this is a different payment, keep the existing paid state and
		// avoid a false merchant alert.
		if ( $settled_intent_id === '' && ( $existing_tx_hash === '' || $incoming_tx_hash === '' ) ) {
			$logger->warning(
				'Could not determine whether confirmation on paid order is a duplicate settlement',
				array(
					'order_id'  => $order->get_id(),
					'intent_id' => $incoming_intent_id,
				)
			);
			return;
		}

		$recorded = array();
		foreach ( (array) $order->get_meta( self::META_DUPLICATE_PAYMENT, false ) as $meta ) {
			$recorded[] = is_object( $meta ) && isset( $meta->value ) ? (string) $meta->value : (string) $meta;
		}
		if ( $incoming_intent_id !== '' && in_array( $incoming_intent_id, $recorded, true ) ) {
			return;
		}

		if ( $incoming_intent_id !== '' ) {
			$order->add_meta_data( self::META_DUPLICATE_PAYMENT, $incoming_intent_id, false );
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: AllScale intent id, 2: transaction hash */
				__( 'AllScale: possible duplicate payment received. Intent: %1$s; transaction: %2$s. Review and refund manually if necessary.', 'allscale-checkout' ),
				$incoming_intent_id !== '' ? $incoming_intent_id : __( 'unknown', 'allscale-checkout' ),
				$incoming_tx_hash !== '' ? $incoming_tx_hash : __( 'unknown', 'allscale-checkout' )
			)
		);
		$order->save();

		$logger->warning(
			'Duplicate payment settlement detected',
			array(
				'order_id'          => $order->get_id(),
				'settled_intent_id' => $settled_intent_id,
				'incoming_intent_id' => $incoming_intent_id,
				'tx_hash'           => $incoming_tx_hash,
			)
		);
		do_action( 'allscale_checkout_duplicate_payment_detected', $order, $context );
	}

	/**
	 * Persist and flag a payment that confirms after order cancellation.
	 *
	 * Stock may already have been restored, so this deliberately leaves the
	 * WooCommerce status unchanged and requires merchant reconciliation.
	 *
	 * @param \WC_Order $order              Cancelled order.
	 * @param string    $incoming_intent_id Incoming intent id.
	 * @param array     $context            Payment context.
	 * @param Logger    $logger             Logger.
	 */
	private static function record_late_payment( \WC_Order $order, $incoming_intent_id, array $context, Logger $logger ) {
		$recorded = array();
		foreach ( (array) $order->get_meta( self::META_LATE_PAYMENT, false ) as $meta ) {
			$recorded[] = is_object( $meta ) && isset( $meta->value ) ? (string) $meta->value : (string) $meta;
		}
		if ( $incoming_intent_id !== '' && in_array( $incoming_intent_id, $recorded, true ) ) {
			return;
		}

		self::persist_meta( $order, Status_Codes::CONFIRMED, $context );
		if ( $incoming_intent_id !== '' ) {
			$order->add_meta_data( self::META_LATE_PAYMENT, $incoming_intent_id, false );
		}

		$paid_cents = isset( $context['paid_cents'] ) ? (int) $context['paid_cents'] : 0;
		$tx_hash    = isset( $context['tx_hash'] ) ? (string) $context['tx_hash'] : '';
		$order->add_order_note(
			sprintf(
				/* translators: 1: received cents, 2: AllScale intent id, 3: transaction hash */
				__( 'AllScale: payment confirmed after this order was cancelled. Received %1$d cents; intent: %2$s; transaction: %3$s. The order was not fulfilled automatically—review stock and refund or fulfil manually.', 'allscale-checkout' ),
				$paid_cents,
				$incoming_intent_id !== '' ? $incoming_intent_id : __( 'unknown', 'allscale-checkout' ),
				$tx_hash !== '' ? $tx_hash : __( 'unknown', 'allscale-checkout' )
			)
		);
		$order->save();

		$logger->warning(
			'Payment confirmed after WooCommerce order cancellation',
			array(
				'order_id'  => $order->get_id(),
				'intent_id' => $incoming_intent_id,
				'tx_hash'   => $tx_hash,
			)
		);
		do_action( 'allscale_checkout_late_payment_detected', $order, $context );
	}

	/**
	 * Refuse to transition an already-paid order into a failure state.
	 *
	 * Defense against out-of-order webhook delivery: if a CONFIRMED webhook
	 * landed first and we then receive a stale FAILED/REJECTED/UNDERPAID/CANCELED/
	 * TIMEOUT webhook, we log and ignore it rather than reverting a paid order.
	 *
	 * @param \WC_Order $order  Order.
	 * @param int       $status Incoming AllScale status.
	 * @param Logger    $logger Logger.
	 * @return bool True if the order was paid and the caller should bail.
	 */
	private static function guard_paid_order( \WC_Order $order, $status, Logger $logger ) {
		if ( ! $order->is_paid() && array() !== self::unverified_confirmations( $order ) ) {
			$logger->warning(
				'Ignoring failure-state status for an order with an unverified confirmation',
				array(
					'order_id'        => $order->get_id(),
					'incoming_status' => (int) $status,
					'wc_status'       => $order->get_status(),
				)
			);
			return true;
		}
		if ( ! $order->is_paid() ) {
			return false;
		}
		$logger->warning(
			'Ignoring failure-state webhook for an already-paid order',
			array(
				'order_id'         => $order->get_id(),
				'incoming_status'  => (int) $status,
				'wc_status'        => $order->get_status(),
			)
		);
		return true;
	}

	/**
	 * The intent amount, in cents, from an AllScale intent object.
	 *
	 * Mirrors the backend's resolve_webhook_amount_cents(): fiat-priced intents
	 * carry amount_cents; stable-coin-priced intents return amount_cents = null
	 * from the details endpoint, and their amount_coins is exactly
	 * amount_cents / 100 by construction, so the cents are recovered from it.
	 * String arithmetic avoids float rounding.
	 *
	 * @param array $data Webhook payload or intent details payload.
	 * @return int Cents, or 0 when no cent-aligned amount is available.
	 */
	public static function intent_amount_cents( array $data ) {
		if ( isset( $data['amount_cents'] ) && is_numeric( $data['amount_cents'] ) ) {
			return max( 0, (int) $data['amount_cents'] );
		}
		if ( ! isset( $data['amount_coins'] ) || ! is_scalar( $data['amount_coins'] ) ) {
			return 0;
		}
		$coins = trim( (string) $data['amount_coins'] );
		if ( ! preg_match( '/^(\d+)(?:\.(\d*))?$/', $coins, $m ) ) {
			return 0;
		}
		$fraction = rtrim( isset( $m[2] ) ? $m[2] : '', '0' );
		if ( strlen( $fraction ) > 2 ) {
			return 0; // Not cent-aligned; treat as unknown rather than truncating.
		}
		return (int) $m[1] * 100 + (int) str_pad( $fraction, 2, '0' );
	}

	/**
	 * The fiat currency enum an AllScale intent was priced in.
	 *
	 * @param array $data Webhook payload or intent details payload.
	 * @return int|null Null when the intent is priced natively in a stable coin.
	 */
	public static function intent_currency( array $data ) {
		return isset( $data['currency'] ) && is_numeric( $data['currency'] ) ? (int) $data['currency'] : null;
	}

	/**
	 * Whether an intent's pricing currency is the order's stored currency.
	 *
	 * Stable-coin pricing (null) always matches: the merchant opted in to charge
	 * the order total as a USDT amount. The "edit" context bypasses filters, so
	 * a currency switcher cannot influence the check.
	 *
	 * @param \WC_Order $order    Order.
	 * @param int|null  $currency AllScale currency enum, or null for stable-coin pricing.
	 * @return bool
	 */
	public static function currency_matches( \WC_Order $order, $currency ) {
		return $currency === null || $currency === Currency::to_enum( $order->get_currency( 'edit' ) );
	}

	/**
	 * Marker value identifying the intent in an unverified-confirmation row.
	 *
	 * @param array $context Payment context.
	 * @return string Intent id, or "1" when the event carried none.
	 */
	private static function unverified_marker( array $context ) {
		$intent_id = isset( $context['intent_id'] ) ? (string) $context['intent_id'] : '';
		return $intent_id !== '' ? $intent_id : '1';
	}

	/**
	 * Intents whose CONFIRMED status is still awaiting a verified amount.
	 *
	 * @param \WC_Order $order Order.
	 * @return string[]
	 */
	private static function unverified_confirmations( \WC_Order $order ) {
		$values = array();
		foreach ( (array) $order->get_meta( self::META_UNVERIFIED_CONFIRMATION, false ) as $meta ) {
			$value = is_object( $meta ) && isset( $meta->value ) ? (string) $meta->value : (string) $meta;
			if ( $value !== '' ) {
				$values[] = $value;
			}
		}
		return $values;
	}

	/**
	 * Persist webhook/details metadata to order meta.
	 *
	 * @param \WC_Order $order  Order.
	 * @param int       $status AllScale status integer.
	 * @param array     $ctx    Context.
	 */
	private static function persist_meta( \WC_Order $order, $status, array $ctx ) {
		$order->update_meta_data( self::META_STATUS, $status );

		foreach (
			array(
				'tx_hash'             => self::META_TX_HASH,
				'payment_method_type' => self::META_PAYMENT_METHOD_TYPE,
				'chain_id'            => self::META_CHAIN_ID,
				'actual_paid_amount'  => self::META_ACTUAL_PAID_AMOUNT,
				'service_fee_amount'  => self::META_SERVICE_FEE_AMOUNT,
				'net_income_amount'   => self::META_NET_INCOME_AMOUNT,
				'coin_symbol'         => self::META_COIN_SYMBOL,
				'amount_coins'        => self::META_AMOUNT_COINS,
			) as $ctx_key => $meta_key
		) {
			if ( isset( $ctx[ $ctx_key ] ) && $ctx[ $ctx_key ] !== '' && $ctx[ $ctx_key ] !== null ) {
				$order->update_meta_data( $meta_key, $ctx[ $ctx_key ] );
			}
		}

		$order->save();
	}
}
