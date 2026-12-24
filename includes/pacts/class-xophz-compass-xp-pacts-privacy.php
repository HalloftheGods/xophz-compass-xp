<?php

/**
 * Pacts in WordPress's personal data tools. Erasing clears what a person typed: their name on seals,
 * proof notes and links, and dispute, decline and ending texts. Seals, fingerprints and the Chronicle
 * stay, and still check out, because they never held any of it.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Privacy {

  const KEY         = 'xophz-hog-pacts';
  const ERASED_NAME = 'Former member';

  private $plugin_name;
  private $version;

  public $filter_hooks = array(
    'wp_privacy_personal_data_exporters' => 'add_exporter',
    'wp_privacy_personal_data_erasers'   => 'add_eraser',
  );

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public function add_exporter( array $exporters ): array {
    $exporters[ self::KEY ] = array( 'exporter_friendly_name' => 'Hall of the Gods Pacts', 'callback' => array( __CLASS__, 'export' ) );
    return $exporters;
  }

  public function add_eraser( array $erasers ): array {
    $erasers[ self::KEY ] = array( 'eraser_friendly_name' => 'Hall of the Gods Pacts', 'callback' => array( __CLASS__, 'erase' ) );
    return $erasers;
  }

  /**
   * Every text a person typed: table, the column naming them, their text columns, and what each
   * becomes when erased.
   */
  private static function texts(): array {
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $p = Xophz_Compass_Xp_Pacts_Schema::table_names();
    return array(
      array( 'Seal', $p['seals'], 'user_id', array( 'typed_name' => self::ERASED_NAME ) ),
      array( 'Proof', $p['proofs'], 'user_id', array( 'note' => '', 'url' => '' ) ),
      array( 'Sent back', $p['proofs'], 'decided_by', array( 'reason' => '' ) ),
      array( 'Dispute', $p['disputes'], 'opened_by', array( 'reason' => '' ) ),
      array( 'Resolution', $p['disputes'], 'proposed_by', array( 'resolution' => '' ) ),
      array( 'Declined terms', $p['terms'], 'declined_by', array( 'decline_reason' => '' ) ),
      array( 'Ended Pact', $t['sprints'], 'ended_by', array( 'ended_reason' => '' ) ),
    );
  }

  public static function export( string $email, int $page = 1 ): array {
    global $wpdb;
    $user = get_user_by( 'email', $email );
    $data = array();
    foreach ( $user ? self::texts() : array() as $group => list( $label, $table, $column, $blank ) ) {
      $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$column} = %d", $user->ID ), ARRAY_A );
      foreach ( $rows as $row ) {
        $data[] = array(
          'group_id'    => self::KEY,
          'group_label' => 'Pacts',
          'item_id'     => "pact-{$group}-{$row['id']}",
          'data'        => array_map( function ( $name ) use ( $label, $row ) {
            return array( 'name' => "{$label}: {$name}", 'value' => (string) $row[ $name ] );
          }, array_keys( $blank ) ),
        );
      }
    }
    return array( 'data' => $data, 'done' => true );
  }

  public static function erase( string $email, int $page = 1 ): array {
    global $wpdb;
    $user    = get_user_by( 'email', $email );
    $t       = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $p       = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $removed = 0;
    if ( $user ) {
      // A Quest keeps a copy of the latest reason it was sent back.
      $removed += (int) $wpdb->query( $wpdb->prepare(
        "UPDATE {$t['quests']} q JOIN {$p['proofs']} w ON w.quest_id = q.id AND w.decided_by = %d AND w.reason = q.sent_back_reason
         SET q.sent_back_reason = '' WHERE q.sent_back_reason <> ''",
        $user->ID
      ) );
      // And of the link last handed in.
      $removed += (int) $wpdb->query( $wpdb->prepare(
        "UPDATE {$t['quests']} q LEFT JOIN {$p['proofs']} w ON w.quest_id = q.id AND w.user_id = %d AND w.url = q.vault_asset_url
         SET q.vault_asset_url = '' WHERE q.vault_asset_url <> '' AND ( w.id IS NOT NULL OR q.submitted_by = %d )",
        $user->ID,
        $user->ID
      ) );
      foreach ( self::texts() as list( , $table, $column, $blank ) ) {
        $removed += (int) $wpdb->update( $table, $blank, array( $column => $user->ID ) );
      }
    }
    return array( 'items_removed' => $removed > 0, 'items_retained' => false, 'messages' => array(), 'done' => true );
  }
}
