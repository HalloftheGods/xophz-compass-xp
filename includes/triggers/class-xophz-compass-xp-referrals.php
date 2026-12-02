<?php

/**
 * Dual-sided referral attribution, first-order payout, and refund clawback
 * engine for Xophz For the XP.
 *
 * Prevents fake-account farming by paying both referrer and referee only after
 * the referred customer completes a qualifying first order (>= min_order_minor),
 * and claws back both payouts if that first order is cancelled or fully refunded.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/triggers
 */

class Xophz_Compass_Xp_Referrals {

  const REST_NAMESPACE = 'xp/v1';
  const COOKIE_NAME    = 'xp_ref_code';
  const META_CODE      = '_xp_referral_code';
  const META_REFERRED  = '_xp_referred_by_user_id';
  const META_PAID_ORD  = '_xp_referral_paid_order_id';

  private $plugin_name;
  private $version;

  public $action_hooks = [
    'init'                 => [ 'capture_referral_query_param', 10 ],
    'user_register'        => [ 'attach_referral_on_register', 15, 1 ],
    'xp_order_rewarded'    => [ 'handle_order_rewarded', 20, 3 ],
    'xp_order_clawed_back' => [ 'handle_order_clawed_back', 20, 4 ],
    'rest_api_init'        => [ 'register_rest_routes', 10 ],
  ];

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public function register_rest_routes(): void {
    register_rest_route( self::REST_NAMESPACE, '/players/(?P<id>\d+)/referral', [
      'methods'             => 'GET',
      'callback'            => [ $this, 'rest_get_player_referral' ],
      'permission_callback' => [ $this, 'can_read_player' ],
    ] );

    register_rest_route( self::REST_NAMESPACE, '/referrals/apply', [
      'methods'             => 'POST',
      'callback'            => [ $this, 'rest_apply_referral' ],
      'permission_callback' => [ $this, 'can_apply_referral' ],
    ] );
  }

  public function can_read_player( $request ): bool {
    $requested = (int) $request->get_param( 'id' );
    $current   = (int) get_current_user_id();
    if ( $current > 0 && $current === $requested ) {
      return true;
    }
    return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
  }

  public function can_apply_referral(): bool {
    return (int) get_current_user_id() > 0;
  }

  public function rest_get_player_referral( $request ) {
    $user_id = (int) $request->get_param( 'id' );
    $code    = self::get_or_create_code( $user_id );
    $home    = function_exists( 'home_url' ) ? home_url( '/' ) : '/';
    $url     = function_exists( 'add_query_arg' ) ? add_query_arg( 'ref', $code, $home ) : $home . '?ref=' . $code;

    return rest_ensure_response( [
      'success'     => true,
      'user_id'     => $user_id,
      'code'        => $code,
      'share_url'   => $url,
      'referred_by' => (int) get_user_meta( $user_id, self::META_REFERRED, true ),
    ] );
  }

  public function rest_apply_referral( $request ) {
    $params    = $request->get_json_params();
    $code      = is_array( $params ) ? (string) ( $params['code'] ?? '' ) : '';
    $target_id = is_array( $params ) && ! empty( $params['user_id'] ) && ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) )
      ? (int) $params['user_id']
      : (int) get_current_user_id();

    return rest_ensure_response( self::attach_referrer( $target_id, $code ) );
  }

  /**
   * Capture ?ref=CODE into a 30-day cookie for new visitors.
   */
  public function capture_referral_query_param(): void {
    if ( empty( $_GET['ref'] ) || headers_sent() ) {
      return;
    }
    $code = Xophz_Compass_Xp_Action_Rules::normalize_referral_code( (string) $_GET['ref'] );
    if ( '' === $code ) {
      return;
    }
    $is_secure = function_exists( 'is_ssl' ) ? is_ssl() : false;
    setcookie( self::COOKIE_NAME, $code, time() + ( 30 * 86400 ), '/', '', $is_secure, true );
    $_COOKIE[ self::COOKIE_NAME ] = $code;
  }

  /**
   * Attach referral attribution when a visitor with an xp_ref_code cookie registers.
   *
   * @param int $user_id
   */
  public function attach_referral_on_register( $user_id ): void {
    $uid = (int) $user_id;
    if ( $uid <= 0 || empty( $_COOKIE[ self::COOKIE_NAME ] ) ) {
      return;
    }
    self::attach_referrer( $uid, (string) $_COOKIE[ self::COOKIE_NAME ] );
  }

  public function handle_order_rewarded( $order_id, $user_id, $snapshot ): void {
    $eligible_minor = is_array( $snapshot ) ? (int) ( $snapshot['eligible_minor'] ?? 0 ) : 0;
    self::process_first_order_referral( (int) $order_id, (int) $user_id, $eligible_minor );
  }

  public function handle_order_clawed_back( $order_id, $user_id, $clawback, $reason = 'refund' ): void {
    self::maybe_clawback_referral_for_order( (int) $order_id, (int) $user_id, (string) $reason );
  }

  /**
   * Get or lazily generate a unique referral code for a user.
   *
   * @param int $user_id
   * @return string
   */
  public static function get_or_create_code( int $user_id ): string {
    if ( $user_id <= 0 ) {
      return '';
    }
    $existing = Xophz_Compass_Xp_Action_Rules::normalize_referral_code( (string) get_user_meta( $user_id, self::META_CODE, true ) );
    if ( '' !== $existing ) {
      return $existing;
    }

    $seed = strtoupper( substr( md5( 'xp_ref_' . $user_id . '_' . uniqid( '', true ) ), 0, 6 ) );
    $code = 'XP' . $seed;
    update_user_meta( $user_id, self::META_CODE, $code );
    return $code;
  }

  /**
   * Look up the user ID that owns a given referral code.
   *
   * @param string $raw_code
   * @return int
   */
  public static function find_user_by_code( string $raw_code ): int {
    $code = Xophz_Compass_Xp_Action_Rules::normalize_referral_code( $raw_code );
    if ( '' === $code || ! function_exists( 'get_users' ) ) {
      return 0;
    }
    $users = get_users( [
      'meta_key'   => self::META_CODE,
      'meta_value' => $code,
      'number'     => 1,
      'fields'     => 'ID',
    ] );
    return ! empty( $users[0] ) ? (int) $users[0] : 0;
  }

  /**
   * Attach a referrer to a referee (once only, with self-referral guard).
   *
   * @param int    $referee_id
   * @param string $raw_code
   * @return array
   */
  public static function attach_referrer( int $referee_id, string $raw_code ): array {
    if ( $referee_id <= 0 ) {
      return [ 'attached' => false, 'reason' => 'invalid_user' ];
    }

    $already_referred = (int) get_user_meta( $referee_id, self::META_REFERRED, true );
    if ( $already_referred > 0 ) {
      return [ 'attached' => false, 'reason' => 'already_attributed', 'referrer_id' => $already_referred ];
    }

    $already_paid = (int) get_user_meta( $referee_id, self::META_PAID_ORD, true );
    if ( $already_paid > 0 ) {
      return [ 'attached' => false, 'reason' => 'already_completed_first_order' ];
    }

    $code        = Xophz_Compass_Xp_Action_Rules::normalize_referral_code( $raw_code );
    $referrer_id = self::find_user_by_code( $code );
    if ( $referrer_id <= 0 ) {
      return [ 'attached' => false, 'reason' => 'code_not_found' ];
    }

    $referrer = function_exists( 'get_user_by' ) ? get_user_by( 'id', $referrer_id ) : null;
    $referee  = function_exists( 'get_user_by' ) ? get_user_by( 'id', $referee_id ) : null;
    $email_a  = is_object( $referrer ) ? (string) ( $referrer->user_email ?? '' ) : '';
    $email_b  = is_object( $referee ) ? (string) ( $referee->user_email ?? '' ) : '';

    if ( Xophz_Compass_Xp_Action_Rules::is_self_referral( $referrer_id, $referee_id, $email_a, $email_b ) ) {
      return [ 'attached' => false, 'reason' => 'self_referral_blocked' ];
    }

    update_user_meta( $referee_id, self::META_REFERRED, $referrer_id );
    update_user_meta( $referee_id, '_xp_referred_code_used', $code );

    return [
      'attached'    => true,
      'referrer_id' => $referrer_id,
      'code'        => $code,
    ];
  }

  /**
   * Pay dual-sided referral bonuses on a referred customer's first qualifying order.
   *
   * @param int      $order_id
   * @param int      $referee_id
   * @param int      $eligible_minor
   * @param int|null $now_ts
   * @return array
   */
  public static function process_first_order_referral(
    int $order_id,
    int $referee_id,
    int $eligible_minor,
    ?int $now_ts = null
  ): array {
    if ( $order_id <= 0 || $referee_id <= 0 ) {
      return [ 'paid' => false, 'reason' => 'invalid_args' ];
    }

    $referrer_id = (int) get_user_meta( $referee_id, self::META_REFERRED, true );
    if ( $referrer_id <= 0 ) {
      return [ 'paid' => false, 'reason' => 'not_referred' ];
    }

    $paid_order = (int) get_user_meta( $referee_id, self::META_PAID_ORD, true );
    if ( $paid_order > 0 ) {
      return [ 'paid' => false, 'reason' => 'already_paid', 'paid_order_id' => $paid_order ];
    }

    $rules         = Xophz_Compass_Xp_Settings::get_action_rules();
    $referrer_rule = $rules['referral_referrer'] ?? null;
    $referee_rule  = $rules['referral_referee'] ?? null;

    $min_order = max(
      (int) ( $referrer_rule['min_order_minor'] ?? 0 ),
      (int) ( $referee_rule['min_order_minor'] ?? 0 )
    );
    if ( $eligible_minor < $min_order ) {
      return [ 'paid' => false, 'reason' => 'below_min_order', 'min_order_minor' => $min_order ];
    }

    $referrer_res = self::pay_referral_side( 'referral_referrer', $referrer_id, $referee_id, $order_id, $referrer_rule, $now_ts );
    $referee_res  = self::pay_referral_side( 'referral_referee', $referee_id, $referrer_id, $order_id, $referee_rule, $now_ts );

    $did_pay = ! empty( $referrer_res['recorded'] ) || ! empty( $referee_res['recorded'] );
    if ( $did_pay ) {
      update_user_meta( $referee_id, self::META_PAID_ORD, $order_id );
      do_action( 'xp_referral_completed', $referrer_id, $referee_id, $order_id );
    }

    return [
      'paid'        => $did_pay,
      'referrer_id' => $referrer_id,
      'referrer'    => $referrer_res,
      'referee'     => $referee_res,
    ];
  }

  /**
   * Claw back both referral payouts when the qualifying first order is cancelled or fully refunded.
   *
   * @param int      $order_id
   * @param int      $referee_id
   * @param string   $reason
   * @param int|null $now_ts
   * @return array
   */
  public static function maybe_clawback_referral_for_order(
    int $order_id,
    int $referee_id,
    string $reason = 'refund',
    ?int $now_ts = null
  ): array {
    $paid_order = (int) get_user_meta( $referee_id, self::META_PAID_ORD, true );
    if ( $paid_order <= 0 || $paid_order !== $order_id ) {
      return [ 'clawed_back' => false, 'reason' => 'not_referral_order' ];
    }

    // Only claw back on cancellation or when 100% of the qualifying order was refunded
    if ( 'cancel' !== $reason ) {
      $earn_row = Xophz_Compass_Xp_Ledger::find_by_idempotency_key( "order_earn:{$order_id}" );
      if ( null !== $earn_row ) {
        $prior = Xophz_Compass_Xp_Ledger::sum_clawbacks_for_source( "wc_order:{$order_id}" );
        $is_full_refund = (int) $prior['gp'] >= (int) $earn_row['gp_delta'];
        if ( ! $is_full_refund ) {
          return [ 'clawed_back' => false, 'reason' => 'partial_refund_retained' ];
        }
      }
    }

    $referrer_id = (int) get_user_meta( $referee_id, self::META_REFERRED, true );
    $r1 = self::clawback_referral_side( "referral_payout:referrer:{$referee_id}", "referral_clawback:referrer:{$referee_id}", $order_id, $reason, $now_ts );
    $r2 = self::clawback_referral_side( "referral_payout:referee:{$referee_id}", "referral_clawback:referee:{$referee_id}", $order_id, $reason, $now_ts );

    return [
      'clawed_back' => ! empty( $r1['recorded'] ) || ! empty( $r2['recorded'] ),
      'referrer_id' => $referrer_id,
      'referrer'    => $r1,
      'referee'     => $r2,
    ];
  }

  private static function pay_referral_side(
    string $rule_slug,
    int $recipient_id,
    int $peer_id,
    int $order_id,
    ?array $rule,
    ?int $now_ts
  ): array {
    if ( ! is_array( $rule ) || empty( $rule['enabled'] ) ) {
      return [ 'recorded' => false, 'reason' => 'rule_disabled' ];
    }
    $side = 'referral_referrer' === $rule_slug ? 'referrer' : 'referee';
    $referee_key = 'referrer' === $side ? $peer_id : $recipient_id;

    $res = Xophz_Compass_Xp_Ledger::record( [
      'user_id'         => $recipient_id,
      'source_type'     => 'referral',
      'source_id'       => "wc_order:{$order_id}",
      'idempotency_key' => "referral_payout:{$side}:{$referee_key}",
      'xp_delta'        => (int) $rule['xp'],
      'ap_delta'        => (int) $rule['ap'],
      'gp_delta'        => (int) $rule['gp'],
      'meta'            => [
        'rule_slug' => $rule_slug,
        'order_id'  => $order_id,
        'peer_id'   => $peer_id,
      ],
      'created_at'      => null !== $now_ts ? gmdate( 'Y-m-d H:i:s', $now_ts ) : null,
    ] );

    if ( ! empty( $res['recorded'] ) ) {
      do_action( 'xophz_compass_record_action', 'referral_converted', $recipient_id, [
        'order_id' => $order_id,
        'peer_id'  => $peer_id,
        'side'     => $side,
      ] );
    }

    return $res;
  }

  private static function clawback_referral_side(
    string $payout_key,
    string $clawback_key,
    int $order_id,
    string $reason,
    ?int $now_ts
  ): array {
    $payout = Xophz_Compass_Xp_Ledger::find_by_idempotency_key( $payout_key );
    if ( null === $payout ) {
      return [ 'recorded' => false, 'reason' => 'payout_not_found' ];
    }
    return Xophz_Compass_Xp_Ledger::record( [
      'user_id'           => (int) $payout['user_id'],
      'source_type'       => 'referral_clawback',
      'source_id'         => "wc_order:{$order_id}",
      'idempotency_key'   => $clawback_key,
      'xp_delta'          => -(int) $payout['xp_delta'],
      'ap_delta'          => -(int) $payout['ap_delta'],
      'gp_delta'          => -(int) $payout['gp_delta'],
      'allow_negative_gp' => true,
      'meta'              => [
        'order_id'   => $order_id,
        'reason'     => $reason,
        'payout_key' => $payout_key,
      ],
      'created_at'        => null !== $now_ts ? gmdate( 'Y-m-d H:i:s', $now_ts ) : null,
    ] );
  }
}
