<?php

/**
 * Bazaar and WooCommerce commerce loyalty bridge for Xophz For the XP.
 *
 * Awards idempotent GP, XP, and AP on completed POS and online WooCommerce
 * orders using dual-gated (XP Level + rolling-window AP) cashback tiers, and
 * proportionally claws back rewards on partial/full refunds and cancellations.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/commerce
 */

class Xophz_Compass_Xp_Commerce_Bridge {

  const REST_NAMESPACE = 'xp/v1';

  private $plugin_name;
  private $version;

  public $action_hooks = [
    'xophz_compass_bazaar_pos_checkout_completed' => [ 'handle_pos_checkout_completed', 20, 2 ],
    'woocommerce_order_status_completed'          => [ 'handle_wc_order_completed', 20, 1 ],
    'woocommerce_payment_complete'                => [ 'handle_wc_payment_complete', 20, 1 ],
    'woocommerce_refund_created'                  => [ 'handle_wc_refund_created', 20, 2 ],
    'woocommerce_order_status_cancelled'          => [ 'handle_wc_order_cancelled', 20, 1 ],
    'woocommerce_order_status_failed'             => [ 'handle_wc_order_cancelled', 20, 1 ],
    'rest_api_init'                               => [ 'register_rest_routes', 10 ],
  ];

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  /**
   * Register commerce loyalty REST endpoints for XP and Bazaar settings/player views.
   */
  public function register_rest_routes(): void {
    register_rest_route( self::REST_NAMESPACE, '/settings/commerce', [
      [
        'methods'             => 'GET',
        'callback'            => [ $this, 'rest_get_commerce_settings' ],
        'permission_callback' => [ $this, 'can_manage_commerce_settings' ],
      ],
      [
        'methods'             => [ 'POST', 'PUT' ],
        'callback'            => [ $this, 'rest_save_commerce_settings' ],
        'permission_callback' => [ $this, 'can_manage_commerce_settings' ],
      ],
    ] );

    register_rest_route( self::REST_NAMESPACE, '/players/(?P<id>\d+)/loyalty', [
      'methods'             => 'GET',
      'callback'            => [ $this, 'rest_get_player_loyalty' ],
      'permission_callback' => [ $this, 'can_read_player_loyalty' ],
    ] );
  }

  public function can_manage_commerce_settings(): bool {
    return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
  }

  public function can_read_player_loyalty( $request ): bool {
    $requested_id = (int) $request->get_param( 'id' );
    $current_id   = (int) get_current_user_id();
    if ( $current_id > 0 && $current_id === $requested_id ) {
      return true;
    }
    return $this->can_manage_commerce_settings();
  }

  public function rest_get_commerce_settings() {
    $commerce = Xophz_Compass_Xp_Settings::get_commerce_settings();
    return rest_ensure_response( [
      'success'              => true,
      'commerce'             => $commerce,
      'gp_per_dollar_credit' => Xophz_Compass_Xp_Commerce_Math::gp_per_dollar_credit( $commerce ),
    ] );
  }

  public function rest_save_commerce_settings( $request ) {
    $params = $request->get_json_params();
    if ( ! is_array( $params ) ) {
      $params = [];
    }
    $saved = Xophz_Compass_Xp_Settings::save_commerce_settings( $params );
    return rest_ensure_response( [
      'success'              => true,
      'commerce'             => $saved,
      'gp_per_dollar_credit' => Xophz_Compass_Xp_Commerce_Math::gp_per_dollar_credit( $saved ),
    ] );
  }

  public function rest_get_player_loyalty( $request ) {
    $user_id = (int) $request->get_param( 'id' );
    return rest_ensure_response( self::get_player_loyalty_summary( $user_id ) );
  }

  /**
   * Build a complete loyalty status summary for a customer (GP value, XP level, active AP, boost tier).
   *
   * @param int      $user_id
   * @param int|null $blog_id
   * @param int|null $now_ts
   * @return array
   */
  public static function get_player_loyalty_summary( int $user_id, ?int $blog_id = null, ?int $now_ts = null ): array {
    $commerce       = Xophz_Compass_Xp_Settings::get_commerce_settings();
    $stats          = Xophz_Compass_Xp_Players::get_user_stats( $user_id, $blog_id );
    $window_days    = (int) $commerce['ap_boost_window_days'];
    $window_seconds = $window_days * 86400;
    $active_ap      = Xophz_Compass_Xp_Ledger::get_user_ap_in_window( $user_id, $window_seconds, $blog_id, $now_ts );
    $next_expiry    = Xophz_Compass_Xp_Ledger::get_next_ap_expiry( $user_id, $window_seconds, $blog_id, $now_ts );
    $level          = (int) ( $stats['level'] ?? 1 );
    $gp_balance     = (int) ( $stats['total_gp'] ?? 0 );
    $tier           = Xophz_Compass_Xp_Commerce_Math::resolve_boost_tier( $level, $active_ap, $commerce );

    return [
      'user_id'              => $user_id,
      'level'                => $level,
      'total_xp'             => (int) ( $stats['total_xp'] ?? 0 ),
      'current_xp'           => (int) ( $stats['current_xp'] ?? 0 ),
      'target_xp'            => (int) ( $stats['target_xp'] ?? 0 ),
      'total_gp'             => $gp_balance,
      'gp_value_minor'       => Xophz_Compass_Xp_Commerce_Math::gp_to_credit_minor( $gp_balance, $commerce ),
      'gp_per_dollar_credit' => Xophz_Compass_Xp_Commerce_Math::gp_per_dollar_credit( $commerce ),
      'active_ap'            => $active_ap,
      'ap_window_days'       => $window_days,
      'next_ap_expiry'       => $next_expiry,
      'active_tier'          => $tier,
      'referral_code'        => class_exists( 'Xophz_Compass_Xp_Referrals' )
        ? Xophz_Compass_Xp_Referrals::get_or_create_code( $user_id )
        : '',
    ];
  }

  /**
   * Bazaar POS checkout completed hook.
   *
   * @param object $order WC_Order instance.
   * @param array  $row   Bazaar checkout row.
   */
  public function handle_pos_checkout_completed( $order, $row = [] ): void {
    if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
      return;
    }
    self::award_order( $order, 'bazaar_pos' );
  }

  /**
   * WooCommerce order transitioned to completed.
   *
   * @param int $order_id
   */
  public function handle_wc_order_completed( $order_id ): void {
    $order = self::resolve_order( (int) $order_id );
    if ( ! $order ) {
      return;
    }
    self::award_order( $order, 'woocommerce' );
  }

  /**
   * WooCommerce payment completed (awards immediately only when trigger_on_status is 'paid').
   *
   * @param int $order_id
   */
  public function handle_wc_payment_complete( $order_id ): void {
    $commerce = Xophz_Compass_Xp_Settings::get_commerce_settings();
    if ( 'paid' !== $commerce['trigger_on_status'] ) {
      return;
    }
    $order = self::resolve_order( (int) $order_id );
    if ( ! $order ) {
      return;
    }
    self::award_order( $order, 'woocommerce' );
  }

  /**
   * WooCommerce refund created (partial or full).
   *
   * @param int   $refund_id
   * @param array $args
   */
  public function handle_wc_refund_created( $refund_id, $args = [] ): void {
    self::clawback_refund( (int) $refund_id, is_array( $args ) ? $args : [] );
  }

  /**
   * WooCommerce order cancelled or failed.
   *
   * @param int $order_id
   */
  public function handle_wc_order_cancelled( $order_id ): void {
    self::clawback_cancellation( (int) $order_id );
  }

  /**
   * Award GP, XP, and AP for a qualifying order (idempotent per order ID).
   *
   * @param object   $order   WC_Order compatible object.
   * @param string   $channel 'bazaar_pos' or 'woocommerce'.
   * @param int|null $now_ts  Optional unix timestamp override for deterministic tests.
   * @return array
   */
  public static function award_order( $order, string $channel = 'woocommerce', ?int $now_ts = null ): array {
    $commerce = Xophz_Compass_Xp_Settings::get_commerce_settings();
    if ( empty( $commerce['enabled'] ) ) {
      return [ 'awarded' => false, 'reason' => 'commerce_disabled' ];
    }

    $order_id = (int) $order->get_id();
    if ( $order_id <= 0 ) {
      return [ 'awarded' => false, 'reason' => 'invalid_order' ];
    }

    $idempotency_key = "order_earn:{$order_id}";
    $existing        = Xophz_Compass_Xp_Ledger::find_by_idempotency_key( $idempotency_key );
    if ( null !== $existing ) {
      return [ 'awarded' => false, 'duplicate' => true, 'reason' => 'already_awarded', 'entry' => $existing ];
    }

    $user_id = (int) $order->get_customer_id();
    if ( $user_id <= 0 ) {
      self::record_guest_skip_note( $order );
      return [ 'awarded' => false, 'reason' => 'guest_order' ];
    }

    $eligible_minor = self::extract_eligible_minor( $order, $commerce );
    if ( $eligible_minor <= 0 ) {
      return [ 'awarded' => false, 'reason' => 'zero_eligible_amount' ];
    }

    $stats          = Xophz_Compass_Xp_Players::get_user_stats( $user_id );
    $level          = (int) ( $stats['level'] ?? 1 );
    $window_seconds = (int) $commerce['ap_boost_window_days'] * 86400;
    $active_ap      = Xophz_Compass_Xp_Ledger::get_user_ap_in_window( $user_id, $window_seconds, null, $now_ts );

    $rewards = Xophz_Compass_Xp_Commerce_Math::calculate_order_rewards(
      $eligible_minor,
      $level,
      $active_ap,
      $commerce
    );

    $has_any_reward = ( $rewards['gp'] + $rewards['xp'] + $rewards['ap'] ) > 0;
    if ( ! $has_any_reward ) {
      return [ 'awarded' => false, 'reason' => 'zero_rewards' ];
    }

    $snapshot = array_merge( $rewards, [
      'order_id'               => $order_id,
      'channel'                => $channel,
      'level_at_earn'          => $level,
      'active_ap_at_earn'      => $active_ap,
      'include_tax'            => (bool) $commerce['include_tax'],
      'include_shipping'       => (bool) $commerce['include_shipping'],
      'base_cashback_percent'  => (float) $commerce['base_cashback_percent'],
    ] );

    $result = Xophz_Compass_Xp_Ledger::record( [
      'user_id'         => $user_id,
      'source_type'     => 'order',
      'source_id'       => "wc_order:{$order_id}",
      'idempotency_key' => $idempotency_key,
      'xp_delta'        => $rewards['xp'],
      'ap_delta'        => $rewards['ap'],
      'gp_delta'        => $rewards['gp'],
      'meta'            => $snapshot,
      'created_at'      => null !== $now_ts ? gmdate( 'Y-m-d H:i:s', $now_ts ) : null,
    ] );

    if ( empty( $result['recorded'] ) ) {
      return [
        'awarded'   => false,
        'duplicate' => ! empty( $result['duplicate'] ),
        'reason'    => (string) ( $result['reason'] ?? 'ledger_failed' ),
        'entry'     => $result['entry'] ?? null,
      ];
    }

    $snapshot['ledger_id'] = (int) ( $result['ledger_id'] ?? 0 );
    self::persist_order_meta( $order, '_xp_reward_ledger_id', $snapshot['ledger_id'] );
    self::persist_order_meta( $order, '_xp_reward_snapshot', wp_json_encode( $snapshot ) );

    $note = sprintf(
      'XP Loyalty awarded: +%d GP (%.1f%% %s, %.2fx), +%d XP, +%d AP [ledger #%d]',
      $rewards['gp'],
      $rewards['cashback_percent'],
      $rewards['tier_label'],
      $rewards['multiplier'],
      $rewards['xp'],
      $rewards['ap'],
      $snapshot['ledger_id']
    );
    self::add_order_note( $order, $note );

    do_action( 'xp_order_rewarded', $order_id, $user_id, $snapshot );

    return [
      'awarded'  => true,
      'snapshot' => $snapshot,
      'ledger'   => $result,
    ];
  }

  /**
   * Proportionally claw back rewards for a WooCommerce refund (partial or full).
   *
   * @param int      $refund_id
   * @param array    $args
   * @param int|null $now_ts
   * @return array
   */
  public static function clawback_refund( int $refund_id, array $args = [], ?int $now_ts = null ): array {
    $commerce = Xophz_Compass_Xp_Settings::get_commerce_settings();
    if ( empty( $commerce['clawback_on_refund'] ) ) {
      return [ 'clawed_back' => false, 'reason' => 'clawback_disabled' ];
    }

    if ( $refund_id <= 0 ) {
      return [ 'clawed_back' => false, 'reason' => 'invalid_refund' ];
    }

    $idempotency_key = "order_refund:{$refund_id}";
    $existing        = Xophz_Compass_Xp_Ledger::find_by_idempotency_key( $idempotency_key );
    if ( null !== $existing ) {
      return [ 'clawed_back' => false, 'duplicate' => true, 'reason' => 'already_clawed_back', 'entry' => $existing ];
    }

    $refund = self::resolve_order( $refund_id );
    if ( ! $refund || ! method_exists( $refund, 'get_parent_id' ) ) {
      return [ 'clawed_back' => false, 'reason' => 'refund_not_found' ];
    }

    $order_id = (int) $refund->get_parent_id();
    $earn_row = Xophz_Compass_Xp_Ledger::find_by_idempotency_key( "order_earn:{$order_id}" );
    if ( null === $earn_row ) {
      return [ 'clawed_back' => false, 'reason' => 'order_not_awarded' ];
    }

    $earn_meta               = is_array( $earn_row['meta'] ?? null ) ? $earn_row['meta'] : [];
    $original_eligible_minor = (int) ( $earn_meta['eligible_minor'] ?? 0 );
    $tax_included            = ! empty( $earn_meta['include_tax'] );
    $shipping_included       = ! empty( $earn_meta['include_shipping'] );

    $refund_minor = self::extract_refund_eligible_minor( $refund, $tax_included, $shipping_included );
    $prior        = Xophz_Compass_Xp_Ledger::sum_clawbacks_for_source( "wc_order:{$order_id}" );

    $clawback = Xophz_Compass_Xp_Commerce_Math::calculate_refund_clawback(
      $refund_minor,
      $original_eligible_minor,
      [
        'gp' => (int) $earn_row['gp_delta'],
        'xp' => (int) $earn_row['xp_delta'],
        'ap' => (int) $earn_row['ap_delta'],
      ],
      $prior
    );

    $has_clawback = ( $clawback['gp'] + $clawback['xp'] + $clawback['ap'] ) > 0;
    if ( ! $has_clawback ) {
      return [ 'clawed_back' => false, 'reason' => 'nothing_remaining' ];
    }

    $user_id = (int) $earn_row['user_id'];
    $result  = Xophz_Compass_Xp_Ledger::record( [
      'user_id'           => $user_id,
      'source_type'       => 'refund',
      'source_id'         => "wc_order:{$order_id}",
      'idempotency_key'   => $idempotency_key,
      'xp_delta'          => -$clawback['xp'],
      'ap_delta'          => -$clawback['ap'],
      'gp_delta'          => -$clawback['gp'],
      'allow_negative_gp' => true,
      'meta'              => [
        'order_id'     => $order_id,
        'refund_id'    => $refund_id,
        'refund_minor' => $refund_minor,
        'ratio'        => $clawback['ratio'],
      ],
      'created_at'        => null !== $now_ts ? gmdate( 'Y-m-d H:i:s', $now_ts ) : null,
    ] );

    if ( empty( $result['recorded'] ) ) {
      return [ 'clawed_back' => false, 'reason' => (string) ( $result['reason'] ?? 'ledger_failed' ) ];
    }

    $order = self::resolve_order( $order_id );
    if ( $order ) {
      $note = sprintf(
        'XP Loyalty refund clawback (refund #%d): -%d GP, -%d XP, -%d AP [ledger #%d]',
        $refund_id,
        $clawback['gp'],
        $clawback['xp'],
        $clawback['ap'],
        (int) ( $result['ledger_id'] ?? 0 )
      );
      self::add_order_note( $order, $note );
    }

    do_action( 'xp_order_clawed_back', $order_id, $user_id, $clawback, 'refund' );

    return [
      'clawed_back' => true,
      'clawback'    => $clawback,
      'ledger'      => $result,
    ];
  }

  /**
   * Claw back all remaining un-clawed-back rewards when an order is cancelled or fails.
   *
   * @param int      $order_id
   * @param int|null $now_ts
   * @return array
   */
  public static function clawback_cancellation( int $order_id, ?int $now_ts = null ): array {
    $commerce = Xophz_Compass_Xp_Settings::get_commerce_settings();
    if ( empty( $commerce['clawback_on_cancel'] ) ) {
      return [ 'clawed_back' => false, 'reason' => 'clawback_disabled' ];
    }

    if ( $order_id <= 0 ) {
      return [ 'clawed_back' => false, 'reason' => 'invalid_order' ];
    }

    $idempotency_key = "order_cancel:{$order_id}";
    $existing        = Xophz_Compass_Xp_Ledger::find_by_idempotency_key( $idempotency_key );
    if ( null !== $existing ) {
      return [ 'clawed_back' => false, 'duplicate' => true, 'reason' => 'already_clawed_back', 'entry' => $existing ];
    }

    $earn_row = Xophz_Compass_Xp_Ledger::find_by_idempotency_key( "order_earn:{$order_id}" );
    if ( null === $earn_row ) {
      return [ 'clawed_back' => false, 'reason' => 'order_not_awarded' ];
    }

    $prior     = Xophz_Compass_Xp_Ledger::sum_clawbacks_for_source( "wc_order:{$order_id}" );
    $remaining = Xophz_Compass_Xp_Commerce_Math::calculate_remaining_clawback(
      [
        'gp' => (int) $earn_row['gp_delta'],
        'xp' => (int) $earn_row['xp_delta'],
        'ap' => (int) $earn_row['ap_delta'],
      ],
      $prior
    );

    $has_remaining = ( $remaining['gp'] + $remaining['xp'] + $remaining['ap'] ) > 0;
    if ( ! $has_remaining ) {
      return [ 'clawed_back' => false, 'reason' => 'nothing_remaining' ];
    }

    $user_id = (int) $earn_row['user_id'];
    $result  = Xophz_Compass_Xp_Ledger::record( [
      'user_id'           => $user_id,
      'source_type'       => 'cancel',
      'source_id'         => "wc_order:{$order_id}",
      'idempotency_key'   => $idempotency_key,
      'xp_delta'          => -$remaining['xp'],
      'ap_delta'          => -$remaining['ap'],
      'gp_delta'          => -$remaining['gp'],
      'allow_negative_gp' => true,
      'meta'              => [ 'order_id' => $order_id ],
      'created_at'        => null !== $now_ts ? gmdate( 'Y-m-d H:i:s', $now_ts ) : null,
    ] );

    if ( empty( $result['recorded'] ) ) {
      return [ 'clawed_back' => false, 'reason' => (string) ( $result['reason'] ?? 'ledger_failed' ) ];
    }

    $order = self::resolve_order( $order_id );
    if ( $order ) {
      $note = sprintf(
        'XP Loyalty cancellation clawback: -%d GP, -%d XP, -%d AP [ledger #%d]',
        $remaining['gp'],
        $remaining['xp'],
        $remaining['ap'],
        (int) ( $result['ledger_id'] ?? 0 )
      );
      self::add_order_note( $order, $note );
    }

    do_action( 'xp_order_clawed_back', $order_id, $user_id, $remaining, 'cancel' );

    return [
      'clawed_back' => true,
      'clawback'    => $remaining,
      'ledger'      => $result,
    ];
  }

  /**
   * Compute eligible order spend in integer minor units (cents).
   *
   * @param object $order
   * @param array  $settings
   * @return int
   */
  public static function extract_eligible_minor( $order, array $settings ): int {
    $total_minor = self::to_minor( $order->get_total() );
    $tax_minor   = method_exists( $order, 'get_total_tax' ) ? self::to_minor( $order->get_total_tax() ) : 0;
    $ship_minor  = method_exists( $order, 'get_shipping_total' ) ? self::to_minor( $order->get_shipping_total() ) : 0;

    $eligible = $total_minor;
    if ( empty( $settings['include_tax'] ) ) {
      $eligible -= $tax_minor;
    }
    if ( empty( $settings['include_shipping'] ) ) {
      $eligible -= $ship_minor;
    }

    if ( method_exists( $order, 'get_meta' ) ) {
      $gp_tender_minor = (int) $order->get_meta( '_xp_gp_redemption_tender_minor', true );
      if ( $gp_tender_minor > 0 ) {
        $eligible -= $gp_tender_minor;
      }
    }

    return max( 0, $eligible );
  }

  /**
   * Compute eligible refunded amount in positive integer minor units (cents).
   *
   * @param object $refund
   * @param bool   $include_tax
   * @param bool   $include_shipping
   * @return int
   */
  public static function extract_refund_eligible_minor( $refund, bool $include_tax, bool $include_shipping ): int {
    $raw_total = method_exists( $refund, 'get_total' ) ? abs( (float) $refund->get_total() ) : 0.0;
    if ( $raw_total <= 0.0 && method_exists( $refund, 'get_amount' ) ) {
      $raw_total = abs( (float) $refund->get_amount() );
    }
    $total_minor = self::to_minor( $raw_total );
    $tax_minor   = method_exists( $refund, 'get_total_tax' ) ? self::to_minor( abs( (float) $refund->get_total_tax() ) ) : 0;
    $ship_minor  = method_exists( $refund, 'get_shipping_total' ) ? self::to_minor( abs( (float) $refund->get_shipping_total() ) ) : 0;

    $eligible = $total_minor;
    if ( ! $include_tax ) {
      $eligible -= $tax_minor;
    }
    if ( ! $include_shipping ) {
      $eligible -= $ship_minor;
    }

    return max( 0, $eligible );
  }

  private static function to_minor( $amount ): int {
    return (int) round( (float) $amount * 100 );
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
      return;
    }
    if ( function_exists( 'update_post_meta' ) ) {
      update_post_meta( (int) $order->get_id(), $key, $value );
    }
  }

  private static function add_order_note( $order, string $note ): void {
    if ( method_exists( $order, 'add_order_note' ) ) {
      $order->add_order_note( $note );
    }
  }

  private static function record_guest_skip_note( $order ): void {
    if ( method_exists( $order, 'get_meta' ) && 'yes' === $order->get_meta( '_xp_reward_skipped_guest', true ) ) {
      return;
    }
    self::persist_order_meta( $order, '_xp_reward_skipped_guest', 'yes' );
    self::add_order_note( $order, 'XP Loyalty skipped: guest checkout (no customer account linked).' );
  }
}
