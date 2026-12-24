<?php

/**
 * Unified database schema for Hall of the Gods (HOG) Sprints:
 * realms, blueprints, sprints, sprint_members, sprint_invites, quests, sprint_ledger, sprint_checkins.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Sprints_Schema {

  const VERSION = '5';
  const OPTION  = 'hog_sprints_db_version';

  private $plugin_name;
  private $version;

  public $action_hooks = array(
    'init' => array( 'maybe_install', 5 ),
  );

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public static function table_names( ?string $prefix = null ): array {
    global $wpdb;
    $p = $prefix ?? $wpdb->prefix;

    return array(
      'realms'          => "{$p}hog_realms",
      'blueprints'      => "{$p}hog_blueprints",
      'sprints'         => "{$p}hog_sprints",
      'sprint_members'  => "{$p}hog_sprint_members",
      'sprint_invites'  => "{$p}hog_sprint_invites",
      'quests'          => "{$p}hog_quests",
      'sprint_ledger'   => "{$p}hog_sprint_ledger",
      'sprint_checkins' => "{$p}hog_sprint_checkins",
    );
  }

  public static function tables( string $prefix, string $charset ): array {
    $t = self::table_names( $prefix );

    return array(
      $t['realms'] => "CREATE TABLE {$t['realms']} (
  id char(36) NOT NULL,
  name varchar(191) NOT NULL,
  slug varchar(191) NOT NULL,
  ui_mode varchar(20) NOT NULL DEFAULT 'tactical',
  custom_domain varchar(255) DEFAULT NULL,
  stripe_account_id varchar(191) DEFAULT NULL,
  owner_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY owner_id (owner_id)
) {$charset};",

      $t['blueprints'] => "CREATE TABLE {$t['blueprints']} (
  id char(36) NOT NULL,
  realm_id char(36) NOT NULL,
  title varchar(191) NOT NULL,
  description text DEFAULT NULL,
  default_duration_days int(11) NOT NULL DEFAULT 30,
  suggested_price_cents bigint(20) NOT NULL DEFAULT 0,
  is_public_marketplace tinyint(1) NOT NULL DEFAULT 0,
  marketplace_price_cents bigint(20) NOT NULL DEFAULT 0,
  template_json longtext NOT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY realm_id (realm_id)
) {$charset};",

      $t['sprints'] => "CREATE TABLE {$t['sprints']} (
  id char(36) NOT NULL,
  realm_id char(36) NOT NULL,
  blueprint_id char(36) DEFAULT NULL,
  title varchar(191) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  target_date date DEFAULT NULL,
  checkin_cadence varchar(100) DEFAULT 'Daily',
  billing_type varchar(20) NOT NULL DEFAULT 'none',
  budget_cents bigint(20) NOT NULL DEFAULT 0,
  deposit_percent int(11) NOT NULL DEFAULT 50,
  client_signed_at datetime DEFAULT NULL,
  invite_code varchar(32) NOT NULL,
  qb_deal_id bigint(20) unsigned DEFAULT 0,
  qb_contact_id bigint(20) unsigned DEFAULT 0,
  party_id bigint(20) unsigned NOT NULL DEFAULT 0,
  kit varchar(32) NOT NULL DEFAULT '',
  sealed_version int(11) NOT NULL DEFAULT 0,
  offered_version int(11) NOT NULL DEFAULT 0,
  chronicle_seq int(11) NOT NULL DEFAULT 0,
  chronicle_hash char(64) NOT NULL DEFAULT '',
  ended_by bigint(20) unsigned NOT NULL DEFAULT 0,
  ended_reason varchar(500) NOT NULL DEFAULT '',
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  UNIQUE KEY invite_code (invite_code),
  KEY realm_id (realm_id),
  KEY status (status),
  KEY party_id (party_id)
) {$charset};",

      $t['sprint_members'] => "CREATE TABLE {$t['sprint_members']} (
  sprint_id char(36) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  role varchar(24) NOT NULL DEFAULT 'member',
  payout_split_percent int(11) NOT NULL DEFAULT 0,
  joined_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (sprint_id, user_id),
  KEY user_id (user_id)
) {$charset};",

      $t['sprint_invites'] => "CREATE TABLE {$t['sprint_invites']} (
  token varchar(64) NOT NULL,
  sprint_id char(36) NOT NULL,
  role varchar(24) NOT NULL DEFAULT 'member',
  seat_id varchar(16) NOT NULL DEFAULT '',
  max_uses int(11) NOT NULL DEFAULT 1,
  uses int(11) NOT NULL DEFAULT 0,
  expires_at datetime DEFAULT NULL,
  revoked_at datetime DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (token),
  KEY sprint_id (sprint_id)
) {$charset};",

      $t['quests'] => "CREATE TABLE {$t['quests']} (
  id char(36) NOT NULL,
  sprint_id char(36) NOT NULL,
  assignee_id bigint(20) unsigned DEFAULT 0,
  promise_id varchar(16) NOT NULL DEFAULT '',
  accepter_id bigint(20) unsigned NOT NULL DEFAULT 0,
  title varchar(255) NOT NULL,
  size varchar(12) NOT NULL DEFAULT '',
  xp_value int(11) NOT NULL DEFAULT 100,
  ap_cost int(11) NOT NULL DEFAULT 10,
  status varchar(24) NOT NULL DEFAULT 'open',
  triggers_payout_percent int(11) NOT NULL DEFAULT 0,
  vault_asset_url text DEFAULT NULL,
  submitted_by bigint(20) unsigned NOT NULL DEFAULT 0,
  submitted_at datetime DEFAULT NULL,
  accepted_by bigint(20) unsigned NOT NULL DEFAULT 0,
  accepted_at datetime DEFAULT NULL,
  sent_back_reason varchar(500) NOT NULL DEFAULT '',
  due_date date DEFAULT NULL,
  sort_order int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY sprint_id (sprint_id),
  KEY assignee_id (assignee_id)
) {$charset};",

      $t['sprint_ledger'] => "CREATE TABLE {$t['sprint_ledger']} (
  id char(36) NOT NULL,
  sprint_id char(36) NOT NULL,
  entry_type varchar(24) NOT NULL,
  description varchar(255) NOT NULL,
  amount_cents bigint(20) NOT NULL,
  billable_to_client tinyint(1) NOT NULL DEFAULT 0,
  stripe_payment_id varchar(191) DEFAULT NULL,
  status varchar(24) NOT NULL DEFAULT 'pending',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  confirmation varchar(16) NOT NULL DEFAULT 'legacy',
  confirmed_by bigint(20) unsigned NOT NULL DEFAULT 0,
  confirmed_at datetime DEFAULT NULL,
  reverses_id char(36) NOT NULL DEFAULT '',
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY sprint_id (sprint_id),
  KEY entry_type (entry_type)
) {$charset};",

      $t['sprint_checkins'] => "CREATE TABLE {$t['sprint_checkins']} (
  id char(36) NOT NULL,
  sprint_id char(36) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  note text NOT NULL,
  xp_awarded int(11) NOT NULL DEFAULT 10,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY sprint_id (sprint_id)
) {$charset};",
    );
  }

  public function maybe_install(): void {
    if ( get_option( self::OPTION ) !== self::VERSION ) {
      self::install();
    }
    Xophz_Compass_Xp_Party_Sprint_Link::dedupe_existing();
  }

  public static function install(): void {
    global $wpdb;

    if ( ! function_exists( 'dbDelta' ) ) {
      require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    }

    $charset = $wpdb->get_charset_collate();
    foreach ( self::tables( $wpdb->prefix, $charset ) as $sql ) {
      dbDelta( $sql );
    }

    // dbDelta never changes whether a column can be empty. A Pact may have no target date.
    $t = self::table_names();
    if ( 'NO' === $wpdb->get_var( "SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$t['sprints']}' AND COLUMN_NAME = 'target_date'" ) ) {
      $wpdb->query( "ALTER TABLE {$t['sprints']} MODIFY target_date date DEFAULT NULL" );
    }

    update_option( self::OPTION, self::VERSION, false );
  }
}
