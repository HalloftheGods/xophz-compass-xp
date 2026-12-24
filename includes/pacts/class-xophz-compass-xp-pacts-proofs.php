<?php

/**
 * What people hand in for a promise or task, and what was decided about it. Every attempt is kept.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Proofs {

  const MAX_NOTE = 2000;

  /** Runs inside Chronicle::transact. */
  public static function add( array $quest, int $user_id, string $note, string $url ): void {
    global $wpdb;
    $p = Xophz_Compass_Xp_Pacts_Schema::table_names();
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->insert( $p['proofs'], array(
      'id'         => Xophz_Compass_Xp_Sprints_Store::uuid(),
      'sprint_id'  => $quest['sprint_id'],
      'quest_id'   => $quest['id'],
      'user_id'    => $user_id,
      'note'       => mb_substr( $note, 0, self::MAX_NOTE ),
      'url'        => $url,
      'result'     => 'waiting',
      'created_at' => gmdate( 'Y-m-d H:i:s' ),
    ) ) );
  }

  /** Record what was decided on the attempt now waiting. Runs inside Chronicle::transact. */
  public static function decide( array $quest, int $user_id, string $result, string $reason = '' ): void {
    global $wpdb;
    $p = Xophz_Compass_Xp_Pacts_Schema::table_names();
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->update(
      $p['proofs'],
      array( 'result' => $result, 'decided_by' => $user_id, 'decided_at' => gmdate( 'Y-m-d H:i:s' ), 'reason' => $reason ),
      array( 'quest_id' => $quest['id'], 'result' => 'waiting' )
    ) );
  }

  /** Newest first. */
  public static function list( string $sprint_id ): array {
    global $wpdb;
    $p    = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p['proofs']} WHERE sprint_id = %s ORDER BY n DESC", $sprint_id ), ARRAY_A );
    return array_map( function ( $row ) {
      return array(
        'id'         => (string) $row['id'],
        'quest_id'   => (string) $row['quest_id'],
        'user_id'    => (int) $row['user_id'],
        'author'     => Xophz_Compass_Xp_Sprints_Store::public_name( (int) $row['user_id'] ),
        'note'       => (string) $row['note'],
        'url'        => (string) $row['url'],
        'result'     => (string) $row['result'],
        'decided_by' => (int) $row['decided_by'],
        'reason'     => (string) $row['reason'],
        'created_at' => mysql_to_rfc3339( $row['created_at'] ) . 'Z',
      );
    }, $rows );
  }
}
