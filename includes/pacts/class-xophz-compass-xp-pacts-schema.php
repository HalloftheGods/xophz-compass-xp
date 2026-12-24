<?php

/**
 * Tables for Hall of the Gods Pacts: terms, seats, seals, proofs, disputes and Chronicle events.
 * The Pact itself is a hog_sprints row. Times in these tables are UTC.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Schema {

  const VERSION = '1';
  const OPTION  = 'hog_pacts_db_version';

  private $plugin_name;
  private $version;

  public $action_hooks = array(
    'init' => array( 'maybe_install', 6 ),
  );

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public static function table_names( ?string $prefix = null ): array {
    global $wpdb;
    $p = $prefix ?? $wpdb->prefix;

    return array(
      'terms'    => "{$p}hog_pact_terms",
      'seats'    => "{$p}hog_pact_seats",
      'seals'    => "{$p}hog_pact_seals",
      'proofs'   => "{$p}hog_pact_proofs",
      'disputes' => "{$p}hog_pact_disputes",
      'events'   => "{$p}hog_pact_events",
    );
  }

  public static function tables( string $prefix, string $charset ): array {
    $t = self::table_names( $prefix );

    return array(
      $t['terms'] => "CREATE TABLE {$t['terms']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sprint_id char(36) NOT NULL,
  version int(11) NOT NULL,
  terms_json longtext NOT NULL,
  fingerprint char(64) NOT NULL,
  state varchar(12) NOT NULL DEFAULT 'draft',
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  declined_by bigint(20) unsigned NOT NULL DEFAULT 0,
  decline_reason varchar(500) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  offered_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY sprint_version (sprint_id, version)
) ENGINE=InnoDB {$charset};",

      $t['seats'] => "CREATE TABLE {$t['seats']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sprint_id char(36) NOT NULL,
  seat_id varchar(16) NOT NULL,
  label varchar(60) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned DEFAULT NULL,
  is_pending tinyint(1) NOT NULL DEFAULT 0,
  sort_order int(11) NOT NULL DEFAULT 0,
  seated_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY sprint_seat (sprint_id, seat_id),
  UNIQUE KEY sprint_user (sprint_id, user_id),
  KEY user_id (user_id)
) ENGINE=InnoDB {$charset};",

      $t['seals'] => "CREATE TABLE {$t['seals']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sprint_id char(36) NOT NULL,
  version int(11) NOT NULL,
  seat_id varchar(16) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  typed_name varchar(191) NOT NULL,
  fingerprint char(64) NOT NULL,
  sealed_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY sprint_version_seat (sprint_id, version, seat_id),
  KEY user_id (user_id)
) ENGINE=InnoDB {$charset};",

      $t['proofs'] => "CREATE TABLE {$t['proofs']} (
  n bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  id char(36) NOT NULL,
  sprint_id char(36) NOT NULL,
  quest_id char(36) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  note text NOT NULL,
  url text NOT NULL,
  result varchar(12) NOT NULL DEFAULT 'waiting',
  decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
  decided_at datetime DEFAULT NULL,
  reason varchar(500) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (n),
  UNIQUE KEY id (id),
  KEY sprint_id (sprint_id),
  KEY quest_id (quest_id),
  KEY user_id (user_id)
) ENGINE=InnoDB {$charset};",

      $t['disputes'] => "CREATE TABLE {$t['disputes']} (
  n bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  id char(36) NOT NULL,
  sprint_id char(36) NOT NULL,
  subject_type varchar(12) NOT NULL,
  subject_id char(36) NOT NULL DEFAULT '',
  opened_by bigint(20) unsigned NOT NULL,
  reason text NOT NULL,
  resolution text NOT NULL,
  proposed_by bigint(20) unsigned NOT NULL DEFAULT 0,
  accepted_by bigint(20) unsigned NOT NULL DEFAULT 0,
  state varchar(12) NOT NULL DEFAULT 'open',
  created_at datetime NOT NULL,
  settled_at datetime DEFAULT NULL,
  PRIMARY KEY  (n),
  UNIQUE KEY id (id),
  KEY sprint_state (sprint_id, state)
) ENGINE=InnoDB {$charset};",

      $t['events'] => "CREATE TABLE {$t['events']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sprint_id char(36) NOT NULL,
  seq int(11) NOT NULL,
  actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  type varchar(32) NOT NULL,
  payload_json text NOT NULL,
  prev_hash char(64) NOT NULL,
  hash char(64) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY sprint_seq (sprint_id, seq)
) ENGINE=InnoDB {$charset};",
    );
  }

  public function maybe_install(): void {
    if ( get_option( self::OPTION ) !== self::VERSION ) {
      self::install();
    }
  }

  /** Without InnoDB a Pact change and its event could part ways, so the version is not recorded. */
  public static function install(): bool {
    global $wpdb;

    if ( ! function_exists( 'dbDelta' ) ) {
      require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    }
    foreach ( self::tables( $wpdb->prefix, $wpdb->get_charset_collate() ) as $sql ) {
      dbDelta( $sql );
    }

    $unsafe = self::tables_without_transactions();
    if ( ! empty( $unsafe ) ) {
      error_log( 'Xophz Compass XP: Pacts need InnoDB tables, but these are not: ' . implode( ', ', $unsafe ) );
      return false;
    }
    update_option( self::OPTION, self::VERSION, true );
    return true;
  }

  /** @return string[] Pact and Sprint tables that are missing or not InnoDB. */
  public static function tables_without_transactions(): array {
    global $wpdb;
    $sprint_tables = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $needed        = array_merge(
      array_values( self::table_names() ),
      array( $sprint_tables['sprints'], $sprint_tables['sprint_members'], $sprint_tables['sprint_invites'], $sprint_tables['quests'], $sprint_tables['sprint_ledger'], $sprint_tables['sprint_checkins'] )
    );
    $marks  = implode( ',', array_fill( 0, count( $needed ), '%s' ) );
    $innodb = $wpdb->get_col(
      $wpdb->prepare( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' AND TABLE_NAME IN ({$marks})", $needed )
    );
    return array_values( array_udiff( $needed, $innodb, 'strcasecmp' ) );
  }
}
