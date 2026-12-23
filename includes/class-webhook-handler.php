<?php
/**
 * Inbound webhook handler.
 *
 * Registered unconditionally from Plugin::boot() — does not depend on the
 * gateway being instantiated. Reads the api_secret from options at request
 * time so credential rotation is supported.
 *
 * @package Allscale\Checkout
 */

namespace Allscale\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Webhook_Handler {

	const WC_API_SLUG       = 'allscale_checkout';
	const TIMESTAMP_TOLERANCE_SECONDS = 300; // ±5 minutes per spec.
	const NONCE_TTL_SECONDS = 600;           // 10-minute nonce TTL.

	/** @var Logger */
	private $logger;

	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	/**
	 * Wire up the WC API endpoint.
	 */
	public function register() {
		add_action( 'woocommerce_api_' . self::WC_API_SLUG, array( $this, 'handle' ) );
	}

	/**
	 * Webhook entrypoint.
	 *
	 * Exits with an appropriate HTTP status; never returns normally.
	 */
	public function handle() {
		$settings = Plugin::settings();
		$api_secret = isset( $settings['api_secret'] ) ? (string) $settings['api_secret'] : '';

		if ( $api_secret === '' ) {
			$this->logger->warning( 'Webhook received but no api_secret is configured' );
			status_header( 503 );
			exit( 'Allscale Checkout not configured' );
		}

		$raw_body = file_get_contents( 'php://input' );
		$webhook_id = isset( $_SERVER['HTTP_X_WEBHOOK_ID'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WEBHOOK_ID'] ) ) : '';
		$timestamp  = isset( $_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ) ) : '';
		$nonce      = isset( $_SERVER['HTTP_X_WEBHOOK_NONCE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WEBHOOK_NONCE'] ) ) : '';
		$signature  = isset( $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ) ) : '';

		if ( $webhook_id === '' || $timestamp === '' || $nonce === '' || $signature === '' ) {
			$this->logger->warning( 'Webhook missing required headers', array( 'webhook_id' => $webhook_id ) );
			status_header( 401 );
			exit( 'Missing webhook headers' );
		}

		if ( abs( time() - (int) $timestamp ) > self::TIMESTAMP_TOLERANCE_SECONDS ) {
			$this->logger->warning(
				'Webhook timestamp outside tolerance',
				array(
					'webhook_id'  => $webhook_id,
					'timestamp'   => $timestamp,
					'server_now'  => time(),
				)
			);
			status_header( 401 );
			exit( 'Webhook timestamp expired' );
		}

		$path = isset( $_SERVER['REQUEST_URI'] )
			? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH )
			: '';

		$verified = Signer::verify_webhook(
			'POST',
			$path,
			'', // query string ignored
			$webhook_id,
			$timestamp,
			$nonce,
			(string) $raw_body,
			$signature,
			$api_secret
		);

		if ( ! $verified ) {
			$this->logger->warning( 'Webhook signature verification failed', array( 'webhook_id' => $webhook_id, 'path' => $path ) );
			status_header( 401 );
			exit( 'Invalid signature' );
		}

		$payload = json_decode( (string) $raw_body, true );
		if ( ! is_array( $payload ) ) {
			$this->logger->warning( 'Webhook body not valid JSON', array( 'webhook_id' => $webhook_id ) );
			status_header( 400 );
			exit( 'Invalid payload' );
		}

		// Verify webhook_id in body matches header (defense in depth).
		if ( isset( $payload['webhook_id'] ) && (string) $payload['webhook_id'] !== $webhook_id ) {
			$this->logger->warning(
				'Webhook id mismatch between header and body',
				array(
					'header_id' => $webhook_id,
					'body_id'   => $payload['webhook_id'],
				)
			);
			status_header( 400 );
			exit( 'Webhook id mismatch' );
		}

		if ( ! $this->process( $payload, $nonce, $webhook_id ) ) {
			status_header( 503 );
			exit( 'Webhook processing deferred' );
		}

		// Health signals.
		update_option( Plugin::OPT_LAST_WEBHOOK_AT, time(), false );
		if ( ! get_option( Plugin::OPT_FIRST_WEBHOOK_AT, 0 ) ) {
			update_option( Plugin::OPT_FIRST_WEBHOOK_AT, time(), false );
		}

		status_header( 200 );
		exit( 'OK' );
	}

	/**
	 * Find the matching order and apply the status.
	 *
	 * @param array  $payload    Decoded webhook body.
	 * @param string $nonce      Verified webhook nonce.
	 * @param string $webhook_id Verified webhook id.
	 * @return bool Whether the webhook can be acknowledged.
	 */
	private function process( array $payload, $nonce, $webhook_id ) {
		$intent_id = isset( $payload['all_scale_checkout_intent_id'] )
			? sanitize_text_field( (string) $payload['all_scale_checkout_intent_id'] )
			: '';

		if ( $intent_id === '' ) {
			$this->logger->warning( 'Webhook payload missing checkout intent id' );
			return true;
		}

		$order = self::find_order_by_intent( $intent_id );
		if ( ! $order ) {
			$this->logger->warning( 'No order matches webhook intent id', array( 'intent_id' => $intent_id ) );
			return false;
		}

		// Allscale sends status = 20 (CONFIRMED) on every payment webhook. A
		// signed payload without one is not treated as paid on receipt alone: the
		// state is read from the intent details endpoint instead, and a failed
		// lookup asks Allscale to retry.
		$details = null;
		if ( isset( $payload['status'] ) ) {
			$status = (int) $payload['status'];
		} else {
			$details = $this->fetch_intent_details( $intent_id );
			if ( $details === null ) {
				return false;
			}
			$status = isset( $details['status'] ) ? (int) $details['status'] : 0;
			$this->logger->warning(
				'Webhook payload carried no status; used the intent details status',
				array(
					'intent_id' => $intent_id,
					'status'    => $status,
				)
			);
		}

		$context = array(
			'intent_id'          => $intent_id,
			'tx_hash'             => isset( $payload['tx_hash'] ) ? (string) $payload['tx_hash'] : '',
			'paid_cents'          => Status_Mapper::intent_amount_cents( $payload ),
			'currency'            => Status_Mapper::intent_currency( $payload ),
			'payment_method_type' => isset( $payload['payment_method_type'] ) ? (int) $payload['payment_method_type'] : null,
			'chain_id'            => isset( $payload['chain_id'] ) ? (int) $payload['chain_id'] : null,
			'coin_symbol'         => isset( $payload['coin_symbol'] ) ? (string) $payload['coin_symbol'] : '',
			'amount_coins'        => isset( $payload['amount_coins'] ) ? (string) $payload['amount_coins'] : '',
			'source'              => 'webhook',
		);

		// A CONFIRMED callback must carry the paid amount and its currency so the
		// mapper can check both against the order. If the webhook omitted either,
		// read it from the intent details endpoint rather than completing an
		// unverified payment. (A null currency is an answer: stable-coin pricing.)
		$has_currency = array_key_exists( 'currency', $payload );
		if ( $status === Status_Codes::CONFIRMED && ( $context['paid_cents'] <= 0 || ! $has_currency ) ) {
			if ( $details === null ) {
				$details = $this->fetch_intent_details( $intent_id );
			}
			if ( $details === null ) {
				return false;
			}
			// Stable-coin-priced intents return amount_cents = null here; the
			// helper recovers the cents from amount_coins.
			if ( $context['paid_cents'] <= 0 ) {
				$context['paid_cents'] = Status_Mapper::intent_amount_cents( $details );
			}
			if ( ! $has_currency ) {
				$context['currency'] = Status_Mapper::intent_currency( $details );
			}
		}

		try {
			$result = Order_Locker::with_lock(
				$order->get_id(),
				function () use ( $order, $status, $context, $payload, $nonce, $webhook_id ) {
					$fresh = wc_get_order( $order->get_id() );
					if ( ! $fresh ) {
						return 'retry';
					}

					$processed_webhooks = array();
					foreach ( (array) $fresh->get_meta( Status_Mapper::META_PROCESSED_WEBHOOK_ID, false ) as $meta ) {
						$processed_webhooks[] = is_object( $meta ) && isset( $meta->value ) ? (string) $meta->value : (string) $meta;
					}
					if ( in_array( $webhook_id, $processed_webhooks, true ) ) {
						$this->logger->debug( 'Webhook id already processed', array( 'webhook_id' => $webhook_id ) );
						return 'already_processed';
					}

					// Claim only after signature and payload validation, and while the
					// order lock is held. A concurrent retry therefore waits for the
					// first request to finish before deciding it was already processed.
					$nonce_claim = Atomic_Lock::acquire(
						'webhook-nonce:' . hash( 'sha256', $nonce ),
						self::NONCE_TTL_SECONDS
					);
					if ( $nonce_claim === false ) {
						$this->logger->debug( 'Webhook nonce already processed', array( 'webhook_id' => $webhook_id ) );
						return 'already_processed';
					}
					if ( $nonce_claim === null ) {
						$this->logger->error( 'Webhook nonce claim storage failed', array( 'webhook_id' => $webhook_id ) );
						return 'retry';
					}

					try {
						Status_Mapper::apply( $fresh, $status, $context, $this->logger );
						$fresh->add_meta_data( Status_Mapper::META_PROCESSED_WEBHOOK_ID, $webhook_id, false );
						$fresh->save();
						do_action( 'allscale_checkout_webhook_after_process', $fresh, $payload );
					} catch ( \Throwable $error ) {
						// Do not burn the nonce when processing failed. A provider retry
						// must be able to claim and process it again.
						Atomic_Lock::release( $nonce_claim );
						throw $error;
					}

					// Successful nonce claims intentionally remain until their TTL.
					return 'processed';
				},
				$this->logger
			);
		} catch ( \Throwable $error ) {
			$this->logger->error(
				'Webhook processing failed; requesting retry',
				array(
					'webhook_id' => $webhook_id,
					'order_id'   => $order->get_id(),
					'error'      => $error->getMessage(),
				)
			);
			return false;
		}

		return $result === 'processed' || $result === 'already_processed';
	}

	/**
	 * Read an intent from the Allscale details endpoint.
	 *
	 * @param string $intent_id Allscale intent id.
	 * @return array|null Intent details, or null when the lookup failed and the
	 *                    webhook should be retried.
	 */
	private function fetch_intent_details( $intent_id ) {
		$settings = Plugin::settings();
		$api      = new Api_Client(
			isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '',
			isset( $settings['api_secret'] ) ? (string) $settings['api_secret'] : '',
			$this->logger
		);
		$details = $api->get_intent_details( $intent_id );
		if ( ! $details->success || ! is_array( $details->data ) ) {
			$this->logger->warning(
				'Could not read intent details for webhook; requesting retry',
				array(
					'intent_id' => $intent_id,
					'code'      => $details->error_code,
				)
			);
			return null;
		}

		return $details->data;
	}

	/**
	 * Look up the WooCommerce order that owns this intent id.
	 *
	 * Reads the current meta key, any superseded intents the order accumulated
	 * through payment retries (Status_Mapper::META_PRIOR_INTENT_ID), and the
	 * legacy 0.1.x key for in-flight orders created before the upgrade.
	 *
	 * @param string $intent_id Allscale intent id.
	 * @return \WC_Order|null
	 */
	public static function find_order_by_intent( $intent_id ) {
		$intent_id = (string) $intent_id;
		if ( $intent_id === '' ) {
			return null;
		}

		$meta_keys = array(
			Status_Mapper::META_INTENT_ID,
			Status_Mapper::META_PRIOR_INTENT_ID,
			'_allscale_checkout_intent_id', // legacy 0.1.x key.
		);
		foreach ( $meta_keys as $meta_key ) {
			// Use meta_key/meta_value, never meta_query: WooCommerce drops
			// meta_query on posts order storage and returns the newest order.
			$orders = wc_get_orders(
				array(
					'limit'      => 1,
					'meta_key'   => $meta_key,  // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $intent_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
			$order  = empty( $orders ) ? null : $orders[0];

			// Whatever the query returned, only accept an order that owns the intent.
			if ( $order instanceof \WC_Order && in_array( $intent_id, Gateway::intent_ids_for( $order ), true ) ) {
				return $order;
			}
		}

		return null;
	}
}
