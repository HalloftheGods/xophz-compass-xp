<?php

/**
 * Configurable WordPress & site engagement triggers for Xophz For the XP.
 *
 * Wires account registration, newsletter/SMS opt-ins, approved comments (with
 * spam/trash clawback), verified WooCommerce product reviews, and exposes REST
 * endpoints for configuring action rules.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/triggers
 */

class Xophz_Compass_Xp_Triggers {

  const REST_NAMESPACE = 'xp/v1';

  private $plugin_name;
  private $version;

  public $action_hooks = [
    'user_register'                       => [ 'handle_user_register', 20, 1 ],
    'xophz_compass_newsletter_subscribed' => [ 'handle_newsletter_subscribed', 20, 3 ],
    'xophz_compass_sms_subscribed'        => [ 'handle_sms_subscribed', 20, 3 ],
    'comment_post'                        => [ 'handle_comment_post', 20, 3 ],
    'transition_comment_status'           => [ 'handle_comment_status_transition', 20, 3 ],
    'rest_api_init'                       => [ 'register_rest_routes', 10 ],
  ];

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public function register_rest_routes(): void {
    register_rest_route( self::REST_NAMESPACE, '/settings/action-rules', [
      [
        'methods'             => 'GET',
        'callback'            => [ $this, 'rest_get_action_rules' ],
        'permission_callback' => [ $this, 'can_manage_rules' ],
      ],
      [
        'methods'             => [ 'POST', 'PUT' ],
        'callback'            => [ $this, 'rest_save_action_rules' ],
        'permission_callback' => [ $this, 'can_manage_rules' ],
      ],
    ] );
  }

  public function can_manage_rules(): bool {
    return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
  }

  public function rest_get_action_rules() {
    return rest_ensure_response( [
      'success'      => true,
      'action_rules' => Xophz_Compass_Xp_Settings::get_action_rules(),
    ] );
  }

  public function rest_save_action_rules( $request ) {
    $params = $request->get_json_params();
    $rules  = is_array( $params ) && isset( $params['action_rules'] ) && is_array( $params['action_rules'] )
      ? $params['action_rules']
      : ( is_array( $params ) ? $params : [] );

    $saved = Xophz_Compass_Xp_Settings::save_action_rules( $rules );
    return rest_ensure_response( [
      'success'      => true,
      'action_rules' => $saved,
    ] );
  }

  public function handle_user_register( $user_id ): void {
    $uid = (int) $user_id;
    if ( $uid <= 0 ) {
      return;
    }
    self::award_action( 'account_register', $uid, 'signup', [ 'trigger' => 'user_register' ] );
  }

  public function handle_newsletter_subscribed( $user_id, $source = 'site', $ref_id = 0 ): void {
    $uid = (int) $user_id;
    if ( $uid <= 0 ) {
      return;
    }
    self::award_action( 'newsletter_signup', $uid, 'email_optin', [
      'source' => (string) $source,
      'ref_id' => (int) $ref_id,
    ] );
  }

  public function handle_sms_subscribed( $user_id, $source = 'site', $ref_id = 0 ): void {
    $uid = (int) $user_id;
    if ( $uid <= 0 ) {
      return;
    }
    self::award_action( 'sms_optin', $uid, 'sms_optin', [
      'source' => (string) $source,
      'ref_id' => (int) $ref_id,
    ] );
  }

  public function handle_comment_post( $comment_id, $comment_approved, $commentdata = [] ): void {
    $is_approved = ( 1 === $comment_approved || '1' === (string) $comment_approved || 'approved' === (string) $comment_approved );
    if ( ! $is_approved ) {
      return;
    }
    $comment = function_exists( 'get_comment' ) ? get_comment( (int) $comment_id ) : null;
    if ( is_object( $comment ) ) {
      self::process_approved_comment( $comment );
    }
  }

  public function handle_comment_status_transition( $new_status, $old_status, $comment ): void {
    if ( ! is_object( $comment ) ) {
      return;
    }
    if ( 'approved' === (string) $new_status ) {
      self::process_approved_comment( $comment );
      return;
    }
    if ( in_array( (string) $new_status, [ 'spam', 'trash' ], true ) ) {
      self::clawback_comment_reward( (int) ( $comment->comment_ID ?? 0 ), (string) $new_status );
    }
  }

  /**
   * Award either a verified WooCommerce product review or a standard approved website comment.
   *
   * @param object   $comment
   * @param int|null $now_ts
   * @return array
   */
  public static function process_approved_comment( $comment, ?int $now_ts = null ): array {
    $comment_id = (int) ( $comment->comment_ID ?? 0 );
    $user_id    = (int) ( $comment->user_id ?? 0 );
    $post_id    = (int) ( $comment->comment_post_ID ?? 0 );

    if ( $comment_id <= 0 || $user_id <= 0 ) {
      return [ 'awarded' => false, 'reason' => 'guest_or_invalid_comment' ];
    }

    $is_review = self::is_product_review( $comment );
    $rule_slug = $is_review ? 'product_review_verified' : 'comment_approved';
    $rules     = Xophz_Compass_Xp_Settings::get_action_rules();
    $rule      = $rules[ $rule_slug ] ?? null;

    if ( ! is_array( $rule ) || empty( $rule['enabled'] ) ) {
      return [ 'awarded' => false, 'reason' => 'rule_disabled' ];
    }

    if ( $is_review && ! empty( $rule['require_verified_owner'] ) ) {
      $is_verified = self::is_verified_product_owner( $user_id, $post_id, (string) ( $comment->comment_author_email ?? '' ) );
      if ( ! $is_verified ) {
        return [ 'awarded' => false, 'reason' => 'unverified_owner' ];
      }
    }

    $item_key = $is_review ? "product:{$post_id}" : "comment:{$comment_id}";
    $res      = self::award_action( $rule_slug, $user_id, $item_key, [
      'comment_id' => $comment_id,
      'post_id'    => $post_id,
      'is_review'  => $is_review,
    ], $now_ts );

    if ( ! empty( $res['awarded'] ) && ! empty( $res['idempotency_key'] ) && function_exists( 'update_comment_meta' ) ) {
      update_comment_meta( $comment_id, '_xp_comment_award_key', $res['idempotency_key'] );
    }

    return $res;
  }

  /**
   * Claw back rewards granted for a comment/review that was later marked spam or trashed.
   *
   * @param int      $comment_id
   * @param string   $reason
   * @param int|null $now_ts
   * @return array
   */
  public static function clawback_comment_reward( int $comment_id, string $reason = 'spam', ?int $now_ts = null ): array {
    if ( $comment_id <= 0 || ! function_exists( 'get_comment_meta' ) ) {
      return [ 'clawed_back' => false, 'reason' => 'invalid_comment' ];
    }

    $award_key = (string) get_comment_meta( $comment_id, '_xp_comment_award_key', true );
    if ( '' === $award_key ) {
      return [ 'clawed_back' => false, 'reason' => 'comment_not_awarded' ];
    }

    $earn_row = Xophz_Compass_Xp_Ledger::find_by_idempotency_key( $award_key );
    if ( null === $earn_row ) {
      return [ 'clawed_back' => false, 'reason' => 'ledger_row_missing' ];
    }

    $clawback_key = "action_clawback:comment:{$comment_id}";
    $res = Xophz_Compass_Xp_Ledger::record( [
      'user_id'           => (int) $earn_row['user_id'],
      'source_type'       => 'action_clawback',
      'source_id'         => (string) $earn_row['source_id'],
      'idempotency_key'   => $clawback_key,
      'xp_delta'          => -(int) $earn_row['xp_delta'],
      'ap_delta'          => -(int) $earn_row['ap_delta'],
      'gp_delta'          => -(int) $earn_row['gp_delta'],
      'allow_negative_gp' => true,
      'meta'              => [
        'comment_id' => $comment_id,
        'reason'     => $reason,
        'award_key'  => $award_key,
      ],
      'created_at'        => null !== $now_ts ? gmdate( 'Y-m-d H:i:s', $now_ts ) : null,
    ] );

    return [
      'clawed_back' => ! empty( $res['recorded'] ),
      'duplicate'   => ! empty( $res['duplicate'] ),
      'ledger'      => $res,
    ];
  }

  /**
   * Award a configured action rule with idempotency and period rate-limit enforcement.
   *
   * @param string   $rule_slug
   * @param int      $user_id
   * @param string   $item_key  Unique scope within the rule (e.g. 'signup', 'comment:42', 'product:99').
   * @param array    $meta
   * @param int|null $now_ts
   * @return array
   */
  public static function award_action(
    string $rule_slug,
    int $user_id,
    string $item_key,
    array $meta = [],
    ?int $now_ts = null
  ): array {
    if ( $user_id <= 0 || '' === trim( $rule_slug ) || '' === trim( $item_key ) ) {
      return [ 'awarded' => false, 'reason' => 'invalid_args' ];
    }

    $rules = Xophz_Compass_Xp_Settings::get_action_rules();
    $rule  = $rules[ $rule_slug ] ?? null;
    if ( ! is_array( $rule ) || empty( $rule['enabled'] ) ) {
      return [ 'awarded' => false, 'reason' => 'rule_disabled' ];
    }

    $idempotency_key = "action:{$rule_slug}:{$user_id}:{$item_key}";
    $existing        = Xophz_Compass_Xp_Ledger::find_by_idempotency_key( $idempotency_key );
    if ( null !== $existing ) {
      return [ 'awarded' => false, 'duplicate' => true, 'reason' => 'already_awarded', 'entry' => $existing ];
    }

    $window_seconds = Xophz_Compass_Xp_Action_Rules::period_window_seconds( (string) $rule['frequency'] );
    $source_prefix  = "action:{$rule_slug}:";
    $existing_count = 0;

    if ( 0 !== $window_seconds ) {
      $existing_count = Xophz_Compass_Xp_Ledger::count_user_source_in_window(
        $user_id,
        'action',
        $source_prefix,
        $window_seconds,
        null,
        $now_ts
      );
    }

    if ( ! Xophz_Compass_Xp_Action_Rules::can_award_within_cap( $rule, $existing_count ) ) {
      return [ 'awarded' => false, 'reason' => 'rate_limited', 'existing_count' => $existing_count ];
    }

    $res = Xophz_Compass_Xp_Ledger::record( [
      'user_id'         => $user_id,
      'source_type'     => 'action',
      'source_id'       => "{$source_prefix}{$item_key}",
      'idempotency_key' => $idempotency_key,
      'xp_delta'        => (int) $rule['xp'],
      'ap_delta'        => (int) $rule['ap'],
      'gp_delta'        => (int) $rule['gp'],
      'meta'            => array_merge( $meta, [ 'rule_slug' => $rule_slug ] ),
      'created_at'      => null !== $now_ts ? gmdate( 'Y-m-d H:i:s', $now_ts ) : null,
    ] );

    if ( empty( $res['recorded'] ) ) {
      return [
        'awarded'   => false,
        'duplicate' => ! empty( $res['duplicate'] ),
        'reason'    => (string) ( $res['reason'] ?? 'ledger_failed' ),
      ];
    }

    do_action( 'xp_action_rule_awarded', $rule_slug, $user_id, $res );
    do_action( 'xophz_compass_record_action', $rule_slug, $user_id, array_merge( $meta, [ 'rule_slug' => $rule_slug ] ) );

    return [
      'awarded'         => true,
      'idempotency_key' => $idempotency_key,
      'rewards'         => [
        'xp' => (int) $rule['xp'],
        'gp' => (int) $rule['gp'],
        'ap' => (int) $rule['ap'],
      ],
      'ledger'          => $res,
    ];
  }

  private static function is_product_review( $comment ): bool {
    if ( 'review' === (string) ( $comment->comment_type ?? '' ) ) {
      return true;
    }
    $post_id = (int) ( $comment->comment_post_ID ?? 0 );
    if ( $post_id > 0 && function_exists( 'get_post_type' ) ) {
      return 'product' === get_post_type( $post_id );
    }
    return false;
  }

  private static function is_verified_product_owner( int $user_id, int $product_id, string $email ): bool {
    if ( $product_id <= 0 ) {
      return false;
    }
    if ( function_exists( 'wc_customer_bought_product' ) ) {
      return (bool) wc_customer_bought_product( $email, $user_id, $product_id );
    }
    return true;
  }
}
