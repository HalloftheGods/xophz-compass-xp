<?php

/**
 * What Hall of the Gods work pays: fixed Quest sizes, a daily Quest XP limit and the paid-plan rule.
 *
 * Sprint, Pact and party rewards go through pay(), which records them in the XP ledger under a key
 * so nothing is paid twice.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Hog_Rewards {

  const SIZES = array(
    'small'  => array( 'xp' => 75, 'ap' => 10 ),
    'medium' => array( 'xp' => 150, 'ap' => 20 ),
    'boss'   => array( 'xp' => 300, 'ap' => 35 ),
  );

  /** Most Quest XP one person can earn on one site in one site day. */
  const DAILY_QUEST_XP_CAP = 600;

  const QUEST_SOURCE = 'hog_sprint_quest';

  /** A known size; anything else is small. */
  public static function sanitize_size( string $size ): string {
    return isset( self::SIZES[ $size ] ) ? $size : 'small';
  }

  /** The nearest size for a blueprint saved before Quests had sizes. Never use it on a live request. */
  public static function size_from_xp( int $xp ): string {
    if ( $xp >= self::SIZES['boss']['xp'] ) {
      return 'boss';
    }
    return $xp >= self::SIZES['medium']['xp'] ? 'medium' : 'small';
  }

  /** The Quest columns a size sets. */
  public static function quest_columns( string $size ): array {
    $size = self::sanitize_size( $size );
    return array(
      'size'     => $size,
      'xp_value' => self::SIZES[ $size ]['xp'],
      'ap_cost'  => self::SIZES[ $size ]['ap'],
    );
  }

  /** The size of a blueprint's Quest: its own, or worked out from its XP when saved without one. */
  public static function template_size( array $quest ): string {
    $size = (string) ( $quest['size'] ?? '' );
    return '' !== $size ? self::sanitize_size( $size ) : self::size_from_xp( (int) ( $quest['xp_value'] ?? 0 ) );
  }

  /**
   * Record a reward once per $key. XP and AP become 0 for someone whose plan does not earn them, the
   * same rule as Players::add_currency.
   *
   * @return array{paid_xp:int, duplicate:bool}
   */
  public static function pay( int $user_id, int $xp, int $ap, int $gp, string $source_type, string $source_id, string $key, string $reason ): array {
    $earns  = self::can_earn_xp( $user_id );
    $result = Xophz_Compass_Xp_Ledger::record(
      array(
        'user_id'         => $user_id,
        'xp_delta'        => $earns ? $xp : 0,
        'ap_delta'        => $earns ? $ap : 0,
        'gp_delta'        => $gp,
        'source_type'     => $source_type,
        'source_id'       => $source_id,
        'idempotency_key' => $key,
        'meta'            => array( 'reason' => $reason ),
      )
    );

    return array(
      'paid_xp'   => $result['recorded'] ? (int) $result['entry']['xp_delta'] : 0,
      'duplicate' => (bool) $result['duplicate'],
    );
  }

  /**
   * Pay a Quest once, with its XP limited to what is left of the day's cap. AP is not limited.
   *
   * @param array $older The Quest's own xp_value and ap_cost, used only when it has no size because
   *                     it was made before sizes. Neither can pay more than a boss.
   * @return array{paid_xp:int, capped:bool}
   */
  public static function pay_quest( int $user_id, string $quest_id, string $size, string $title, array $older = array() ): array {
    global $wpdb;
    $boss    = self::SIZES['boss'];
    $unsized = '' === $size && isset( $older['xp_value'], $older['ap_cost'] );
    $reward  = $unsized
      ? array( 'xp' => min( (int) $older['xp_value'], $boss['xp'] ), 'ap' => min( (int) $older['ap_cost'], $boss['ap'] ) )
      : self::SIZES[ self::sanitize_size( $size ) ];

    // One payment at a time per person, or two at once could each see the same XP left for the day.
    $lock = "hog_quest_xp_{$wpdb->prefix}{$user_id}";
    $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock ) );
    try {
      $xp   = min( $reward['xp'], self::quest_xp_left_today( $user_id ) );
      $paid = self::pay( $user_id, $xp, $reward['ap'], 0, self::QUEST_SOURCE, $quest_id, 'hog_quest_verify_' . $quest_id, 'Verified Quest: ' . $title );
    } finally {
      $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
    }

    return array(
      'paid_xp' => $paid['paid_xp'],
      'capped'  => $xp < $reward['xp'] && ! $paid['duplicate'] && self::can_earn_xp( $user_id ),
    );
  }

  private static function can_earn_xp( int $user_id ): bool {
    return Xophz_Compass_Xp_Players::allows_standard_customer_xp_ap() || Xophz_Compass_Xp_Players::is_pro_user( $user_id );
  }

  /** The ledger stores UTC, so the site day's midnights are converted before summing. */
  private static function quest_xp_left_today( int $user_id ): int {
    global $wpdb;
    $table    = Xophz_Compass_Xp_Ledger::table_name();
    $today    = current_time( 'Y-m-d' );
    $tomorrow = gmdate( 'Y-m-d', strtotime( $today . ' +1 day UTC' ) );
    $earned   = (int) $wpdb->get_var(
      $wpdb->prepare(
        "SELECT COALESCE(SUM(xp_delta), 0) FROM {$table}
         WHERE user_id = %d AND blog_id = %d AND source_type = %s AND created_at >= %s AND created_at < %s",
        $user_id,
        get_current_blog_id(),
        self::QUEST_SOURCE,
        get_gmt_from_date( $today . ' 00:00:00' ),
        get_gmt_from_date( $tomorrow . ' 00:00:00' )
      )
    );
    return max( 0, self::DAILY_QUEST_XP_CAP - $earned );
  }
}
