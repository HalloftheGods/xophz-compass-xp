<?php

/**
 * GP checkout redemption engine for Bazaar POS and WooCommerce online checkout.
 *
 * Supports:
 * 1. Single-use customer-locked GP voucher coupons (XPGP-XXXXXX) that work
 *    natively inside Bazaar POS (zero pricing_drift) and WooCommerce checkout.
 * 2. Native WooCommerce checkout negative fee via WC session (xp_redeem_gp).
 * 3. Unused voucher voiding and automatic GP restoration on order cancellation
 *    or partial/full refunds.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/commerce
 */

class Xophz_Compass_Xp_Redemption {

  const REST_NAMESPACE = 'xp/v1';
  const VOUCHER_PREFIX = 'XPGP-';
  const SESSION_KEY    = 'xp_redeem_gp';

  private $plugin_name;
  private $version;

  public $action_hooks = [
    'rest_api_init'                      => [ 'register_rest_routes', 10 ],
    'woocommerce_cart_calculate_fees'    => [ 'apply_wc_cart_gp_fee', 20, 1 ],
    'woocommerce_checkout_order_created' => [ 'commit_wc_checkout_redemption', 20, 1 ],
    'woocommerce_order_status_cancelled' => [ 'handle_order_cancelled', 25, 1 ],
    'woocommerce_order_status_failed'    => [ 'handle_order_cancelled', 25, 1 ],
    'woocommerce_refund_created'         => [ 'handle_refund_created', 25, 2 ],
  ];

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public function register_rest_routes(): void {
    register_rest_route( self::REST_NAMESPACE, '/redemption/quote', [
      'methods'             => 'POST',
      'callback'            => [ $this, 'rest_quote' ],
      'permission_callback' => [ $this, 'can_access_redemption' ],
    ] );

    register_rest_route( self::REST_NAMESPACE, '/redemption/voucher', [
      'methods'             => 'POST',
      'callback'            => [ $this, 'rest_mint_voucher' ],
      'permission_callback' => [ $this, 'can_access_redemption' ],
    ] );

    register_rest_route( self::REST_NAMESPACE, '/redemption/voucher/(?P<code>[A-Za-z0-9-]+)', [
      'methods'             => 'DELETE',
      'callback'            => [ $this, 'rest_void_voucher' ],
      'permission_callback' => [ $this, 'can_access_redemption' ],
    ] );

    register_rest_route( self::REST_NAMESPACE, '/redemption/wc-session', [
      'methods'             => 'POST',
      'callback'            => [ $this, 'rest_set_wc_session' ],
      'permission_callback' => [ $this, 'can_access_redemption' ],
    ] );
  }

  public function can_access_redemption(): bool {
    return (int) get_current_user_id() > 0;
  }

  public function rest_quote( $request ) {
    $params         = $this->read_json_params( $request );
    $user_id        = $this->resolve_target_user_id( $params );
    $subtotal_minor = (int) ( $params['order_subtotal_minor'] ?? 0 );
    $requested_gp   = array_key_exists( 'requested_gp', $params ) && null !== $params['requested_gp']
      ? (int) $params['requested_gp']
      : null;

    return rest_ensure_response( [
      'success' => true,
      'quote'   => self::quote_for_user( $user_id, $subtotal_minor, $requested_gp ),
    ] );
  }

  public function rest_mint_voucher( $request ) {
    $params         = $this->read_json_params( $request );
    $user_id        = $this->resolve_target_user_id( $params );
    $subtotal_minor = (int) ( $params['order_subtotal_minor'] ?? 0 );
    $requested_gp   = array_key_exists( 'requested_gp', $params ) && null !== $params['requested_gp']
      ? (int) $params['requested_gp']
      : null;

    $result = self::mint_voucher( $user_id, $subtotal_minor, $requested_gp );
    return rest_ensure_response( $result );
  }

  public function rest_void_voucher( $request ) {
    $code       = (string) $request->get_param( 'code' );
    $acting_id  = (int) get_current_user_id();
    $is_manager = current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
    return rest_ensure_response( self::void_unused_voucher( $code, $acting_id, $is_manager ) );
  }

  public function rest_set_wc_session( $request ) {
    $params       = $this->read_json_params( $request );
    $user_id      = (int) get_current_user_id();
    $requested_gp = max( 0, (int) ( $params['requested_gp'] ?? 0 ) );

    if ( ! function_exists( 'WC' ) || ! WC()->session ) {
      return rest_ensure_response( [ 'success' => false, 'reason' => 'wc_session_unavailable' ] );
    }

    if ( 0 === $requested_gp ) {
      WC()->session->set( self::SESSION_KEY, 0 );
      return rest_ensure_response( [ 'success' => true, 'gp_queued' => 0 ] );
    }

    $subtotal_minor = WC()->cart ? (int) round( (float) WC()->cart->get_subtotal() * 100 ) : 0;
    $quote          = self::quote_for_user( $user_id, $subtotal_minor, $requested_gp );
    if ( empty( $quote['can_redeem'] ) ) {
      WC()->session->set( self::SESSION_KEY, 0 );
      return rest_ensure_response( [ 'success' => false, 'reason' => $quote['reason'], 'quote' => $quote ] );
    }

    WC()->session->set( self::SESSION_KEY, (int) $quote['gp_to_spend'] );
    return rest_ensure_response( [ 'success' => true, 'gp_queued' => (int) $quote['gp_to_spend'], 'quote' => $quote ] );
  }

  /**
   * Apply negative GP store-credit fee during WooCommerce cart calculation.
   *
   * @param object $cart WC_Cart instance.
   */
  public function apply_wc_cart_gp_fee( $cart ): void {
    if ( ! is_object( $cart ) || ! function_exists( 'WC' ) || ! WC()->session ) {
      return;
    }
    $user_id      = (int) get_current_user_id();
    $requested_gp = (int) WC()->session->get( self::SESSION_KEY, 0 );
    if ( $user_id <= 0 || $requested_gp <= 0 ) {
      return;
    }

    $subtotal_minor = (int) round( max( 0.0, (float) $cart->get_subtotal() - (float) $cart->get_discount_total() ) * 100 );
    $quote          = self::quote_for_user( $user_id, $subtotal_minor, $requested_gp );
    if ( empty( $quote['can_redeem'] ) || $quote['credit_minor'] <= 0 ) {
      return;
    }

    $discount_dollars = round( $quote['credit_minor'] / 100, 2 );
    $label            = sprintf( 'GP Store Credit (%s GP)', number_format( (int) $quote['gp_to_spend'] ) );
    $cart->add_fee( $label, -$discount_dollars, false );
  }

  /**
   * Atomically deduct queued GP when a WooCommerce online order is created.
   *
   * @param object $order WC_Order instance.
   */
  public function commit_wc_checkout_redemption( $order ): void {
    if ( ! is_object( $order ) || ! function_exists( 'WC' ) || ! WC()->session ) {
      return;
    }
    $requested_gp = (int) WC()->session->get( self::SESSION_KEY, 0 );
    if ( $requested_gp <= 0 ) {
      return;
    }

    $order_id = (int) $order->get_id();
    $user_id  = (int) $order->get_customer_id();
    if ( $user_id <= 0 ) {
      $user_id = (int) get_current_user_id();
    }

    $subtotal_minor = (int) round( max( 0.0, (float) $order->get_subtotal() - (float) $order->get_discount_total() ) * 100 );
    $quote          = self::quote_for_user( $user_id, $subtotal_minor, $requested_gp );
    WC()->session->set( self::SESSION_KEY, 0 );

    if ( empty( $quote['can_redeem'] ) ) {
      return;
    }

    $res = Xophz_Compass_Xp_Ledger::record( [
      'user_id'         => $user_id,
      'source_type'     => 'redemption',
      'source_id'       => "wc_order:{$order_id}",
      'idempotency_key' => "order_redeem:{$order_id}",
      'xp_delta'        => 0,
      'ap_delta'        => 0,
      'gp_delta'        => -(int) $quote['gp_to_spend'],
      'meta'            => [
        'order_id'     => $order_id,
        'gp_spent'     => (int) $quote['gp_to_spend'],
        'credit_minor' => (int) $quote['credit_minor'],
      ],
    ] );

    if ( ! empty( $res['recorded'] ) ) {
      self::persist_order_meta( $order, '_xp_gp_redemption_gp_spent', (int) $quote['gp_to_spend'] );
      self::persist_order_meta( $order, '_xp_gp_redemption_credit_minor', (int) $quote['credit_minor'] );
      self::persist_order_meta( $order, '_xp_gp_redemption_user_id', $user_id );
      if ( method_exists( $order, 'add_order_note' ) ) {
        $order->add_order_note( sprintf(
          'XP GP redeemed at checkout: -%d GP ($%.2f store credit) [ledger #%d]',
          (int) $quote['gp_to_spend'],
          $quote['credit_minor'] / 100,
          (int) ( $res['ledger_id'] ?? 0 )
        ) );
      }
      do_action( 'xp_gp_redeemed', $order_id, $user_id, $quote );
    }
  }

  public function handle_order_cancelled( $order_id ): void {
    self::restore_on_cancel( (int) $order_id );
  }

  public function handle_refund_created( $refund_id, $args = [] ): void {
    self::restore_on_refund( (int) $refund_id, is_array( $args ) ? $args : [] );
  }

  /**
   * Compute live redemption quote for a user against an order subtotal in cents.
   *
   * @param int      $user_id
   * @param int      $order_subtotal_minor
   * @param int|null $requested_gp
   * @return array
   */
  public static function quote_for_user( int $user_id, int $order_subtotal_minor, ?int $requested_gp = null ): array {
    $commerce = Xophz_Compass_Xp_Settings::get_commerce_settings();
    $stats    = Xophz_Compass_Xp_Players::get_user_stats( $user_id );
    $balance  = (int) ( $stats['total_gp'] ?? 0 );
    return Xophz_Compass_Xp_Commerce_Math::calculate_redemption_quote(
      $balance,
      $order_subtotal_minor,
      $requested_gp,
      $commerce
    );
  }

  /**
   * Atomically deduct GP and mint a single-use customer-locked WooCommerce voucher coupon.
   *
   * @param int         $user_id
   * @param int         $order_subtotal_minor
   * @param int|null    $requested_gp
   * @param string|null $forced_code Optional deterministic code override for tests.
   * @param int|null    $now_ts
   * @return array
   */
  public static function mint_voucher(
    int $user_id,
    int $order_subtotal_minor,
    ?int $requested_gp = null,
    ?string $forced_code = null,
    ?int $now_ts = null
  ): array {
    if ( $user_id <= 0 ) {
      return [ 'success' => false, 'reason' => 'invalid_user' ];
    }

    $quote = self::quote_for_user( $user_id, $order_subtotal_minor, $requested_gp );
    if ( empty( $quote['can_redeem'] ) ) {
      return [ 'success' => false, 'reason' => $quote['reason'], 'quote' => $quote ];
    }

    if ( ! class_exists( 'WC_Coupon' ) ) {
      return [ 'success' => false, 'reason' => 'woocommerce_unavailable' ];
    }

    $now        = $now_ts ?? time();
    $code       = $forced_code ? strtoupper( trim( $forced_code ) ) : self::generate_voucher_code( $user_id );
    $gp_spent   = (int) $quote['gp_to_spend'];
    $credit_min = (int) $quote['credit_minor'];
    $expires_ts = $now + ( 30 * 86400 );

    $ledger_res = Xophz_Compass_Xp_Ledger::record( [
      'user_id'         => $user_id,
      'source_type'     => 'redemption',
      'source_id'       => "gp_voucher:{$code}",
      'idempotency_key' => "gp_voucher:{$code}",
      'xp_delta'        => 0,
      'ap_delta'        => 0,
      'gp_delta'        => -$gp_spent,
      'meta'            => [
        'voucher_code' => $code,
        'gp_spent'     => $gp_spent,
        'credit_minor' => $credit_min,
        'expires_at'   => gmdate( 'Y-m-d H:i:s', $expires_ts ),
      ],
      'created_at'      => gmdate( 'Y-m-d H:i:s', $now ),
    ] );

    if ( empty( $ledger_res['recorded'] ) ) {
      return [ 'success' => false, 'reason' => (string) ( $ledger_res['reason'] ?? 'ledger_failed' ) ];
    }

    $coupon = new WC_Coupon();
    $coupon->set_code( $code );
    $coupon->set_discount_type( 'fixed_cart' );
    $coupon->set_amount( number_format( $credit_min / 100, 2, '.', '' ) );
    $coupon->set_usage_limit( 1 );
    $coupon->set_usage_limit_per_user( 1 );
    $coupon->set_date_expires( $expires_ts );
    $coupon->set_description( sprintf( 'XP GP Store Credit (%d GP) for user #%d', $gp_spent, $user_id ) );

    $user = function_exists( 'get_user_by' ) ? get_user_by( 'id', $user_id ) : null;
    if ( is_object( $user ) && ! empty( $user->user_email ) ) {
      $coupon->set_email_restrictions( [ (string) $user->user_email ] );
    }

    $coupon->update_meta_data( '_xp_gp_voucher_code', $code );
    $coupon->update_meta_data( '_xp_gp_voucher_user_id', $user_id );
    $coupon->update_meta_data( '_xp_gp_voucher_gp_spent', $gp_spent );
    $coupon->update_meta_data( '_xp_gp_voucher_credit_minor', $credit_min );
    $coupon->save();

    $new_stats = Xophz_Compass_Xp_Players::get_user_stats( $user_id );
    do_action( 'xp_gp_voucher_minted', $code, $user_id, $gp_spent, $credit_min );

    return [
      'success'       => true,
      'code'          => $code,
      'coupon_id'     => (int) $coupon->get_id(),
      'gp_spent'      => $gp_spent,
      'credit_minor'  => $credit_min,
      'expires_at'    => gmdate( 'Y-m-d H:i:s', $expires_ts ),
      'balance_after' => (int) ( $new_stats['total_gp'] ?? 0 ),
    ];
  }

  /**
   * Void an unused GP voucher coupon and restore 100% of spent GP back to the ledger.
   *
   * @param string   $raw_code
   * @param int      $acting_user_id
   * @param bool     $is_manager
   * @param int|null $now_ts
   * @return array
   */
  public static function void_unused_voucher(
    string $raw_code,
    int $acting_user_id,
    bool $is_manager = false,
    ?int $now_ts = null
  ): array {
    $code = strtoupper( trim( $raw_code ) );
    if ( '' === $code || ! class_exists( 'WC_Coupon' ) ) {
      return [ 'success' => false, 'reason' => 'invalid_voucher' ];
    }

    $coupon = new WC_Coupon( $code );
    if ( ! $coupon->get_id() ) {
      return [ 'success' => false, 'reason' => 'voucher_not_found' ];
    }

    $owner_id = (int) $coupon->get_meta( '_xp_gp_voucher_user_id', true );
    $gp_spent = (int) $coupon->get_meta( '_xp_gp_voucher_gp_spent', true );
    if ( $owner_id <= 0 || $gp_spent <= 0 ) {
      return [ 'success' => false, 'reason' => 'not_an_xp_voucher' ];
    }

    if ( ! $is_manager && $acting_user_id !== $owner_id ) {
      return [ 'success' => false, 'reason' => 'forbidden' ];
    }

    if ( (int) $coupon->get_usage_count() > 0 ) {
      return [ 'success' => false, 'reason' => 'voucher_already_used' ];
    }

    $restore_res = Xophz_Compass_Xp_Ledger::record( [
      'user_id'         => $owner_id,
      'source_type'     => 'redemption_restore',
      'source_id'       => "gp_voucher:{$code}",
      'idempotency_key' => "gp_voucher_void:{$code}",
      'xp_delta'        => 0,
      'ap_delta'        => 0,
      'gp_delta'        => $gp_spent,
      'meta'            => [ 'voucher_code' => $code, 'reason' => 'unused_void' ],
      'created_at'      => null !== $now_ts ? gmdate( 'Y-m-d H:i:s', $now_ts ) : null,
    ] );

    if ( ! empty( $restore_res['recorded'] ) ) {
      $coupon->delete( true );
      $stats = Xophz_Compass_Xp_Players::get_user_stats( $owner_id );
      return [
        'success'       => true,
        'code'          => $code,
        'gp_restored'   => $gp_spent,
        'balance_after' => (int) ( $stats['total_gp'] ?? 0 ),
      ];
    }

    return [
      'success'   => false,
      'duplicate' => ! empty( $restore_res['duplicate'] ),
      'reason'    => (string) ( $restore_res['reason'] ?? 'restore_failed' ),
    ];
  }

  /**
   * Restore 100% of remaining un-restored redeemed GP when an order is cancelled or fails.
   *
   * @param int      $order_id
   * @param int|null $now_ts
   * @return array
   */
  public static function restore_on_cancel( int $order_id, ?int $now_ts = null ): array {
    $order = self::resolve_order( $order_id );
    if ( ! $order ) {
      return [ 'restored' => false, 'reason' => 'order_not_found' ];
    }

    $redemption = self::extract_order_redemption( $order );
    if ( $redemption['gp_spent'] <= 0 || $redemption['user_id'] <= 0 ) {
      return [ 'restored' => false, 'reason' => 'no_gp_redeemed' ];
    }

    $already_restored = self::sum_restored_gp_for_order( $order_id );
    $remaining_gp     = max( 0, $redemption['gp_spent'] - $already_restored );
    if ( $remaining_gp <= 0 ) {
      return [ 'restored' => false, 'reason' => 'already_fully_restored' ];
    }

    $res = Xophz_Compass_Xp_Ledger::record( [
      'user_id'         => $redemption['user_id'],
      'source_type'     => 'redemption_restore',
      'source_id'       => "wc_order:{$order_id}",
      'idempotency_key' => "gp_restore_cancel:{$order_id}",
      'xp_delta'        => 0,
      'ap_delta'        => 0,
      'gp_delta'        => $remaining_gp,
      'meta'            => [ 'order_id' => $order_id, 'reason' => 'order_cancelled' ],
      'created_at'      => null !== $now_ts ? gmdate( 'Y-m-d H:i:s', $now_ts ) : null,
    ] );

    if ( ! empty( $res['recorded'] ) ) {
      if ( method_exists( $order, 'add_order_note' ) ) {
        $order->add_order_note( sprintf( 'XP GP restored on cancellation: +%d GP [ledger #%d]', $remaining_gp, (int) ( $res['ledger_id'] ?? 0 ) ) );
      }
      do_action( 'xp_gp_redemption_restored', $order_id, $redemption['user_id'], $remaining_gp, 'cancel' );
    }

    return [
      'restored'    => ! empty( $res['recorded'] ),
      'duplicate'   => ! empty( $res['duplicate'] ),
      'gp_restored' => ! empty( $res['recorded'] ) ? $remaining_gp : 0,
    ];
  }

  /**
   * Proportionally restore redeemed GP when an order is partially or fully refunded.
   *
   * @param int      $refund_id
   * @param array    $args
   * @param int|null $now_ts
   * @return array
   */
  public static function restore_on_refund( int $refund_id, array $args = [], ?int $now_ts = null ): array {
    $refund = self::resolve_order( $refund_id );
    if ( ! $refund || ! method_exists( $refund, 'get_parent_id' ) ) {
      return [ 'restored' => false, 'reason' => 'refund_not_found' ];
    }

    $order_id = (int) $refund->get_parent_id();
    $order    = self::resolve_order( $order_id );
    if ( ! $order ) {
      return [ 'restored' => false, 'reason' => 'order_not_found' ];
    }

    $redemption = self::extract_order_redemption( $order );
    if ( $redemption['gp_spent'] <= 0 || $redemption['user_id'] <= 0 ) {
      return [ 'restored' => false, 'reason' => 'no_gp_redeemed' ];
    }

    $refund_total = method_exists( $refund, 'get_total' ) ? abs( (float) $refund->get_total() ) : 0.0;
    if ( $refund_total <= 0.0 && method_exists( $refund, 'get_amount' ) ) {
      $refund_total = abs( (float) $refund->get_amount() );
    }

    $refund_minor        = (int) round( $refund_total * 100 );
    $order_total_minor   = (int) round( abs( (float) $order->get_total() ) * 100 );
    $already_restored    = self::sum_restored_gp_for_order( $order_id );
    $restore_gp          = Xophz_Compass_Xp_Commerce_Math::calculate_redemption_restore(
      $refund_minor,
      $order_total_minor,
      $redemption['gp_spent'],
      $already_restored
    );

    if ( $restore_gp <= 0 ) {
      return [ 'restored' => false, 'reason' => 'nothing_to_restore' ];
    }

    $res = Xophz_Compass_Xp_Ledger::record( [
      'user_id'         => $redemption['user_id'],
      'source_type'     => 'redemption_restore',
      'source_id'       => "wc_order:{$order_id}",
      'idempotency_key' => "gp_restore_refund:{$refund_id}",
      'xp_delta'        => 0,
      'ap_delta'        => 0,
      'gp_delta'        => $restore_gp,
      'meta'            => [ 'order_id' => $order_id, 'refund_id' => $refund_id, 'reason' => 'order_refund' ],
      'created_at'      => null !== $now_ts ? gmdate( 'Y-m-d H:i:s', $now_ts ) : null,
    ] );

    if ( ! empty( $res['recorded'] ) ) {
      if ( method_exists( $order, 'add_order_note' ) ) {
        $order->add_order_note( sprintf( 'XP GP restored on refund #%d: +%d GP [ledger #%d]', $refund_id, $restore_gp, (int) ( $res['ledger_id'] ?? 0 ) ) );
      }
      do_action( 'xp_gp_redemption_restored', $order_id, $redemption['user_id'], $restore_gp, 'refund' );
    }

    return [
      'restored'    => ! empty( $res['recorded'] ),
      'duplicate'   => ! empty( $res['duplicate'] ),
      'gp_restored' => ! empty( $res['recorded'] ) ? $restore_gp : 0,
    ];
  }

  /**
   * Extract total GP redeemed on an order from either WC checkout fee meta or XPGP voucher coupons.
   *
   * @param object $order
   * @return array ['user_id' => int, 'gp_spent' => int, 'credit_minor' => int]
   */
  public static function extract_order_redemption( $order ): array {
    $gp_spent     = 0;
    $credit_minor = 0;
    $user_id      = method_exists( $order, 'get_customer_id' ) ? (int) $order->get_customer_id() : 0;

    if ( method_exists( $order, 'get_meta' ) ) {
      $fee_gp = (int) $order->get_meta( '_xp_gp_redemption_gp_spent', true );
      if ( $fee_gp > 0 ) {
        $gp_spent     += $fee_gp;
        $credit_minor += (int) $order->get_meta( '_xp_gp_redemption_credit_minor', true );
        $meta_uid      = (int) $order->get_meta( '_xp_gp_redemption_user_id', true );
        if ( $meta_uid > 0 ) {
          $user_id = $meta_uid;
        }
      }
    }

    if ( method_exists( $order, 'get_coupon_codes' ) && class_exists( 'WC_Coupon' ) ) {
      foreach ( (array) $order->get_coupon_codes() as $code ) {
        $coupon = new WC_Coupon( (string) $code );
        if ( ! $coupon->get_id() ) {
          continue;
        }
        $v_gp = (int) $coupon->get_meta( '_xp_gp_voucher_gp_spent', true );
        if ( $v_gp > 0 ) {
          $gp_spent     += $v_gp;
          $credit_minor += (int) $coupon->get_meta( '_xp_gp_voucher_credit_minor', true );
          $v_uid         = (int) $coupon->get_meta( '_xp_gp_voucher_user_id', true );
          if ( $v_uid > 0 ) {
            $user_id = $v_uid;
          }
        }
      }
    }

    return [
      'user_id'      => $user_id,
      'gp_spent'     => $gp_spent,
      'credit_minor' => $credit_minor,
    ];
  }

  private static function sum_restored_gp_for_order( int $order_id ): int {
    global $wpdb;
    $blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
    $table   = Xophz_Compass_Xp_Ledger::table_name();
    $sql     = $wpdb->prepare(
      "SELECT COALESCE(SUM(gp_delta), 0) FROM {$table} WHERE blog_id = %d AND source_id = %s AND source_type = %s",
      $blog_id,
      "wc_order:{$order_id}",
      'redemption_restore'
    );
    return max( 0, (int) $wpdb->get_var( $sql ) );
  }

  private static function generate_voucher_code( int $user_id ): string {
    $token = strtoupper( substr( md5( 'xpgp_' . $user_id . '_' . uniqid( '', true ) ), 0, 8 ) );
    return self::VOUCHER_PREFIX . $token;
  }

  private static function resolve_order( int $order_id ) {
    if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
      return null;
    }
    $order = wc_get_order( $order_id );
    return is_object( $order ) ? $order : null;
  }

  private static function persist_order_meta( $order, string $key, $value ): void {
    if ( method_exists( $order, 'update_meta_data' ) && method_exists( $order, 'save_meta_data' ) ) {
      $order->update_meta_data( $key, $value );
      $order->save_meta_data();
    }
  }

  private function read_json_params( $request ): array {
    $params = $request->get_json_params();
    return is_array( $params ) ? $params : [];
  }

  private function resolve_target_user_id( array $params ): int {
    $is_manager = current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
    if ( $is_manager && ! empty( $params['user_id'] ) ) {
      return (int) $params['user_id'];
    }
    return (int) get_current_user_id();
  }
}
