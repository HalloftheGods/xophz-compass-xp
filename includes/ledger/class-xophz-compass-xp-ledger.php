<?php

/**
 * Unified immutable SQL ledger for Xophz For the XP.
 *
 * Stores every GP, XP, and AP delta with a unique idempotency key so commerce
 * orders, partial refunds, cancellations, and site triggers can never double-fire
 * and rolling-window AP queries run directly from indexed timestamps.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/ledger
 */

class Xophz_Compass_Xp_Ledger {

  const VERSION = '1';
  const OPTION  = 'xp_ledger_db_version';

  private $plugin_name;
  private $version;

  public $action_hooks = [
    'init' => [ 'maybe_install', 5 ],
  ];

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  /**
   * Full table name for the active site.
   *
   * @return string
   */
  public static function table_name(): string {
    global $wpdb;
    return $wpdb->prefix . 'xp_ledger';
  }

  /**
   * CREATE TABLE statement formatted for WordPress dbDelta.
   *
   * @param string $prefix  Site table prefix.
   * @param string $charset Charset and collation clause.
   * @return array          Table name => SQL.
   */
  public static function tables( string $prefix, string $charset ): array {
    $table = "{$prefix}xp_ledger";
    return [
      $table => "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
  user_id bigint(20) unsigned NOT NULL,
  source_type varchar(32) NOT NULL,
  source_id varchar(64) NOT NULL,
  idempotency_key varchar(128) NOT NULL,
  xp_delta int(11) NOT NULL DEFAULT 0,
  ap_delta int(11) NOT NULL DEFAULT 0,
  gp_delta int(11) NOT NULL DEFAULT 0,
  meta_json longtext,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_idempotency (idempotency_key),
  KEY idx_user_window (user_id, blog_id, created_at),
  KEY idx_source (source_type, source_id)
) {$charset};",
    ];
  }

  /**
   * Install or upgrade the ledger table once per schema version.
   */
  public function maybe_install(): void {
    if ( get_option( self::OPTION, '' ) === self::VERSION ) {
      return;
    }
    self::install();
  }

  /**
   * Run dbDelta for the ledger table and persist the schema version.
   */
  public static function install(): void {
    global $wpdb;
    if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) ) {
      require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    }
    if ( ! function_exists( 'dbDelta' ) ) {
      return;
    }
    $tables = self::tables( $wpdb->prefix, $wpdb->get_charset_collate() );
    foreach ( $tables as $sql ) {
      dbDelta( $sql );
    }
    update_option( self::OPTION, self::VERSION );
  }

  /**
   * Record an idempotent ledger entry and synchronize cached player totals.
   *
   * @param array $entry {
   *   @type int         $user_id           Required user ID.
   *   @type int|null    $blog_id           Optional site ID (defaults to current site).
   *   @type string      $source_type       order|refund|cancel|action|referral|level_up|admin|redemption
   *   @type string      $source_id         e.g. wc_order:123
   *   @type string      $idempotency_key   Unique key preventing double writes.
   *   @type int         $xp_delta          Signed integer XP delta.
   *   @type int         $ap_delta          Signed integer AP delta.
   *   @type int         $gp_delta          Signed integer GP delta.
   *   @type array       $meta              Optional metadata snapshot.
   *   @type bool        $allow_negative_gp Whether GP may go below zero (true for refund clawbacks).
   *   @type string|null $created_at        Optional UTC/GMT datetime 'Y-m-d H:i:s'.
   * }
   * @return array
   */
  public static function record( array $entry ): array {
    global $wpdb;

    $user_id         = (int) ( $entry['user_id'] ?? 0 );
    $idempotency_key = trim( (string) ( $entry['idempotency_key'] ?? '' ) );
    $xp_delta        = (int) ( $entry['xp_delta'] ?? 0 );
    $ap_delta        = (int) ( $entry['ap_delta'] ?? 0 );
    $gp_delta        = (int) ( $entry['gp_delta'] ?? 0 );

    $is_valid_user = $user_id > 0;
    $has_key       = '' !== $idempotency_key;
    $has_delta     = ( 0 !== $xp_delta ) || ( 0 !== $ap_delta ) || ( 0 !== $gp_delta );

    if ( ! $is_valid_user || ! $has_key || ! $has_delta ) {
      return [
        'recorded'  => false,
        'duplicate' => false,
        'reason'    => 'invalid_entry',
        'entry'     => null,
      ];
    }

    $existing = self::find_by_idempotency_key( $idempotency_key );
    if ( null !== $existing ) {
      return [
        'recorded'  => false,
        'duplicate' => true,
        'reason'    => 'duplicate_idempotency_key',
        'entry'     => $existing,
      ];
    }

    $blog_id = isset( $entry['blog_id'] ) && (int) $entry['blog_id'] > 0
      ? (int) $entry['blog_id']
      : self::current_blog_id();

    $source_type = substr( (string) ( $entry['source_type'] ?? 'action' ), 0, 32 );
    $source_id   = substr( (string) ( $entry['source_id'] ?? '' ), 0, 64 );
    $meta_json   = isset( $entry['meta'] ) && is_array( $entry['meta'] )
      ? wp_json_encode( $entry['meta'] )
      : null;
    $created_at  = ! empty( $entry['created_at'] )
      ? (string) $entry['created_at']
      : gmdate( 'Y-m-d H:i:s' );

    $inserted = $wpdb->insert(
      self::table_name(),
      [
        'blog_id'         => $blog_id,
        'user_id'         => $user_id,
        'source_type'     => $source_type,
        'source_id'       => $source_id,
        'idempotency_key' => substr( $idempotency_key, 0, 128 ),
        'xp_delta'        => $xp_delta,
        'ap_delta'        => $ap_delta,
        'gp_delta'        => $gp_delta,
        'meta_json'       => $meta_json,
        'created_at'      => $created_at,
      ],
      [ '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' ]
    );

    if ( false === $inserted ) {
      $race_existing = self::find_by_idempotency_key( $idempotency_key );
      return [
        'recorded'  => false,
        'duplicate' => null !== $race_existing,
        'reason'    => null !== $race_existing ? 'duplicate_idempotency_key' : 'db_insert_failed',
        'entry'     => $race_existing,
      ];
    }

    $ledger_id = (int) $wpdb->insert_id;
    $allow_neg = ! empty( $entry['allow_negative_gp'] );
    $stats     = self::sync_player_totals( $user_id, $xp_delta, $ap_delta, $gp_delta, $blog_id, $allow_neg );

    return [
      'recorded'  => true,
      'duplicate' => false,
      'ledger_id' => $ledger_id,
      'entry'     => [
        'id'              => $ledger_id,
        'blog_id'         => $blog_id,
        'user_id'         => $user_id,
        'source_type'     => $source_type,
        'source_id'       => $source_id,
        'idempotency_key' => $idempotency_key,
        'xp_delta'        => $xp_delta,
        'ap_delta'        => $ap_delta,
        'gp_delta'        => $gp_delta,
        'meta'            => isset( $entry['meta'] ) && is_array( $entry['meta'] ) ? $entry['meta'] : [],
        'created_at'      => $created_at,
      ],
      'stats'     => $stats,
    ];
  }

  /**
   * Look up a single ledger row by its unique idempotency key.
   *
   * @param string $idempotency_key
   * @return array|null
   */
  public static function find_by_idempotency_key( string $idempotency_key ): ?array {
    global $wpdb;
    $table = self::table_name();
    $sql   = $wpdb->prepare( "SELECT * FROM {$table} WHERE idempotency_key = %s LIMIT 1", $idempotency_key );
    $row   = $wpdb->get_row( $sql, ARRAY_A );
    return is_array( $row ) ? self::hydrate_row( $row ) : null;
  }

  /**
   * Sum negative clawbacks already recorded for a source_id across one or more source_types.
   * Returns positive magnitudes ['gp' => int, 'xp' => int, 'ap' => int].
   *
   * @param string   $source_id
   * @param array    $source_types
   * @param int|null $blog_id
   * @return array
   */
  public static function sum_clawbacks_for_source( string $source_id, array $source_types = [ 'refund', 'cancel' ], ?int $blog_id = null ): array {
    global $wpdb;
    $blog_id = $blog_id ?: self::current_blog_id();
    $table   = self::table_name();

    if ( empty( $source_types ) ) {
      return [ 'gp' => 0, 'xp' => 0, 'ap' => 0 ];
    }

    $placeholders = implode( ', ', array_fill( 0, count( $source_types ), '%s' ) );
    $params       = array_merge( [ $blog_id, $source_id ], array_values( $source_types ) );
    $sql          = $wpdb->prepare(
      "SELECT COALESCE(SUM(xp_delta), 0) AS xp_sum, COALESCE(SUM(ap_delta), 0) AS ap_sum, COALESCE(SUM(gp_delta), 0) AS gp_sum
       FROM {$table}
       WHERE blog_id = %d AND source_id = %s AND source_type IN ({$placeholders})",
      ...$params
    );
    $row = $wpdb->get_row( $sql, ARRAY_A );

    if ( ! is_array( $row ) ) {
      return [ 'gp' => 0, 'xp' => 0, 'ap' => 0 ];
    }

    return [
      'xp' => abs( min( 0, (int) ( $row['xp_sum'] ?? 0 ) ) ),
      'ap' => abs( min( 0, (int) ( $row['ap_sum'] ?? 0 ) ) ),
      'gp' => abs( min( 0, (int) ( $row['gp_sum'] ?? 0 ) ) ),
    ];
  }

  /**
   * Sum active AP for a user within a rolling lookback window (in seconds).
   *
   * @param int      $user_id
   * @param int      $window_seconds
   * @param int|null $blog_id
   * @param int|null $now_ts         Optional unix timestamp override for deterministic tests.
   * @return float
   */
  public static function get_user_ap_in_window( int $user_id, int $window_seconds, ?int $blog_id = null, ?int $now_ts = null ): float {
    global $wpdb;
    if ( $user_id <= 0 || $window_seconds <= 0 ) {
      return 0.0;
    }
    $blog_id = $blog_id ?: self::current_blog_id();
    $now     = $now_ts ?? time();
    $cutoff  = gmdate( 'Y-m-d H:i:s', $now - $window_seconds );
    $table   = self::table_name();

    $sql = $wpdb->prepare(
      "SELECT COALESCE(SUM(ap_delta), 0) FROM {$table} WHERE user_id = %d AND blog_id = %d AND created_at >= %s",
      $user_id,
      $blog_id,
      $cutoff
    );
    $sum = $wpdb->get_var( $sql );
    return max( 0.0, (float) $sum );
  }

  /**
   * Find the earliest positive AP grant still inside the rolling window so UI can show expiry countdown.
   *
   * @param int      $user_id
   * @param int      $window_seconds
   * @param int|null $blog_id
   * @param int|null $now_ts
   * @return array|null
   */
  public static function get_next_ap_expiry( int $user_id, int $window_seconds, ?int $blog_id = null, ?int $now_ts = null ): ?array {
    global $wpdb;
    if ( $user_id <= 0 || $window_seconds <= 0 ) {
      return null;
    }
    $blog_id = $blog_id ?: self::current_blog_id();
    $now     = $now_ts ?? time();
    $cutoff  = gmdate( 'Y-m-d H:i:s', $now - $window_seconds );
    $table   = self::table_name();

    $sql = $wpdb->prepare(
      "SELECT ap_delta, created_at FROM {$table}
       WHERE user_id = %d AND blog_id = %d AND ap_delta > 0 AND created_at >= %s
       ORDER BY created_at ASC LIMIT 1",
      $user_id,
      $blog_id,
      $cutoff
    );
    $row = $wpdb->get_row( $sql, ARRAY_A );
    if ( ! is_array( $row ) || empty( $row['created_at'] ) ) {
      return null;
    }

    $earned_ts  = strtotime( $row['created_at'] . ' UTC' );
    $expires_ts = $earned_ts + $window_seconds;
    $seconds_left = max( 0, $expires_ts - $now );

    return [
      'ap'             => (int) $row['ap_delta'],
      'earned_at'      => (string) $row['created_at'],
      'expires_at'     => gmdate( 'Y-m-d H:i:s', $expires_ts ),
      'days_remaining' => (int) ceil( $seconds_left / 86400 ),
    ];
  }

  /**
   * Count positive ledger rows for a user matching a source_type and source_id prefix.
   * When window_seconds < 0, counts all-time; when > 0, counts since now - window_seconds.
   *
   * @param int      $user_id
   * @param string   $source_type
   * @param string   $source_prefix
   * @param int      $window_seconds
   * @param int|null $blog_id
   * @param int|null $now_ts
   * @return int
   */
  public static function count_user_source_in_window(
    int $user_id,
    string $source_type,
    string $source_prefix,
    int $window_seconds = -1,
    ?int $blog_id = null,
    ?int $now_ts = null
  ): int {
    global $wpdb;
    if ( $user_id <= 0 ) {
      return 0;
    }
    $blog_id = $blog_id ?: self::current_blog_id();
    $table   = self::table_name();
    $like    = $source_prefix . '%';

    if ( $window_seconds > 0 ) {
      $now    = $now_ts ?? time();
      $cutoff = gmdate( 'Y-m-d H:i:s', $now - $window_seconds );
      $sql    = $wpdb->prepare(
        "SELECT COUNT(*) FROM {$table}
         WHERE user_id = %d AND blog_id = %d AND source_type = %s AND source_id LIKE %s AND created_at >= %s",
        $user_id,
        $blog_id,
        $source_type,
        $like,
        $cutoff
      );
    } else {
      $sql = $wpdb->prepare(
        "SELECT COUNT(*) FROM {$table}
         WHERE user_id = %d AND blog_id = %d AND source_type = %s AND source_id LIKE %s",
        $user_id,
        $blog_id,
        $source_type,
        $like
      );
    }

    return (int) $wpdb->get_var( $sql );
  }

  /**
   * Fetch recent ledger entries for a user.
   *
   * @param int      $user_id
   * @param int      $limit
   * @param int|null $blog_id
   * @return array
   */
  public static function get_user_history( int $user_id, int $limit = 50, ?int $blog_id = null ): array {
    global $wpdb;
    if ( $user_id <= 0 ) {
      return [];
    }
    $blog_id = $blog_id ?: self::current_blog_id();
    $limit   = max( 1, min( 200, $limit ) );
    $table   = self::table_name();

    $sql  = $wpdb->prepare(
      "SELECT * FROM {$table} WHERE user_id = %d AND blog_id = %d ORDER BY id DESC LIMIT %d",
      $user_id,
      $blog_id,
      $limit
    );
    $rows = $wpdb->get_results( $sql, ARRAY_A );
    if ( ! is_array( $rows ) ) {
      return [];
    }
    return array_map( [ self::class, 'hydrate_row' ], $rows );
  }

  private static function hydrate_row( array $row ): array {
    $meta = [];
    if ( ! empty( $row['meta_json'] ) && is_string( $row['meta_json'] ) ) {
      $decoded = json_decode( $row['meta_json'], true );
      if ( is_array( $decoded ) ) {
        $meta = $decoded;
      }
    }
    return [
      'id'              => (int) ( $row['id'] ?? 0 ),
      'blog_id'         => (int) ( $row['blog_id'] ?? 1 ),
      'user_id'         => (int) ( $row['user_id'] ?? 0 ),
      'source_type'     => (string) ( $row['source_type'] ?? '' ),
      'source_id'       => (string) ( $row['source_id'] ?? '' ),
      'idempotency_key' => (string) ( $row['idempotency_key'] ?? '' ),
      'xp_delta'        => (int) ( $row['xp_delta'] ?? 0 ),
      'ap_delta'        => (int) ( $row['ap_delta'] ?? 0 ),
      'gp_delta'        => (int) ( $row['gp_delta'] ?? 0 ),
      'meta'            => $meta,
      'created_at'      => (string) ( $row['created_at'] ?? '' ),
    ];
  }

  /**
   * Apply signed currency deltas to cached player meta and fire level-up hooks.
   *
   * @param int  $user_id
   * @param int  $xp_delta
   * @param int  $ap_delta
   * @param int  $gp_delta
   * @param int  $blog_id
   * @param bool $allow_negative_gp
   * @return array|null
   */
  public static function sync_player_totals(
    int $user_id,
    int $xp_delta,
    int $ap_delta,
    int $gp_delta,
    int $blog_id,
    bool $allow_negative_gp = false
  ): ?array {
    if ( $user_id <= 0 || ! class_exists( 'Xophz_Compass_Xp_Players' ) ) {
      return null;
    }

    $stats           = Xophz_Compass_Xp_Players::get_user_stats( $user_id, $blog_id );
    $old_level       = (int) ( $stats['level'] ?? 1 );
    $site_key_prefix = "_xp_s{$blog_id}_";
    $is_primary_site = ( 1 === $blog_id ) || ! ( function_exists( 'is_multisite' ) && is_multisite() );

    $deltas = [
      'xp' => $xp_delta,
      'ap' => $ap_delta,
      'gp' => $gp_delta,
    ];

    foreach ( $deltas as $slug => $delta ) {
      if ( 0 === $delta ) {
        continue;
      }

      $current_val  = (int) ( $stats[ "total_{$slug}" ] ?? 0 );
      $new_val      = $current_val + $delta;
      $should_clamp = ( 'gp' !== $slug ) || ! $allow_negative_gp;
      if ( $should_clamp && $new_val < 0 ) {
        $new_val = 0;
      }

      update_user_meta( $user_id, "{$site_key_prefix}total_{$slug}", $new_val );
      if ( $is_primary_site ) {
        update_user_meta( $user_id, "_xp_total_{$slug}", $new_val );
      }
      update_user_meta( $user_id, "xp_{$slug}", $new_val );
    }

    $new_stats = Xophz_Compass_Xp_Players::get_user_stats( $user_id, $blog_id );
    if ( (int) ( $new_stats['level'] ?? 1 ) > $old_level ) {
      do_action( 'xophz_compass_user_leveled_up', $user_id, $new_stats['level'], $old_level, $blog_id );
      if ( class_exists( 'Xophz_Compass_Xp_Logs' ) ) {
        do_action( 'xophz_compass_record_action', 'level_up', $user_id, [ 'new_level' => $new_stats['level'], 'site_id' => $blog_id ] );
      }
    }

    return $new_stats;
  }

  private static function current_blog_id(): int {
    return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
  }
}
