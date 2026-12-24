<?php

/**
 * How a Pact moves between statuses. Everything here runs inside Chronicle::transact.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Lifecycle {

  /** Everyone has sealed: these terms are now what the Pact is, and its promises become Quests. */
  public static function take_effect( array $row, array $version, array $seats ): void {
    $id    = (string) $row['id'];
    $terms = $version['terms'];
    if ( (int) $row['sealed_version'] > 0 ) {
      Xophz_Compass_Xp_Pacts_Terms::update_version( $id, (int) $row['sealed_version'], array( 'state' => 'replaced' ) );
    }
    Xophz_Compass_Xp_Pacts_Terms::update_version( $id, $version['version'], array( 'state' => 'sealed' ) );
    Xophz_Compass_Xp_Pacts_Terms::update_sprint( $id, array(
      'status'          => 'active',
      'sealed_version'  => $version['version'],
      'offered_version' => 0,
      'title'           => sanitize_text_field( $terms['title'] ),
      'billing_type'    => $terms['money']['billing_type'],
      'budget_cents'    => $terms['money']['budget_cents'],
      'deposit_percent' => $terms['money']['deposit_percent'],
      'target_date'     => $terms['target_date'],
      'checkin_cadence' => (string) $terms['checkin_cadence'],
    ) );
    self::sync_promises( $id, $terms['promises'], array_map( 'intval', array_column( $seats, 'user_id', 'seat_id' ) ) );
    Xophz_Compass_Xp_Pacts_Seats::sync( $id, $terms, null );
    Xophz_Compass_Xp_Pacts_Chronicle::append( $id, get_current_user_id(), 'took_effect', array( 'version' => $version['version'], 'fingerprint' => $version['fingerprint'] ) );
    self::prove_if_done( $id );
  }

  /** One Quest per promise. Accepted ones never change; a dropped one is withdrawn. */
  private static function sync_promises( string $sprint_id, array $promises, array $people ): void {
    global $wpdb;
    $t        = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $rows     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['quests']} WHERE sprint_id = %s AND promise_id <> ''", $sprint_id ), ARRAY_A );
    $existing = array_column( $rows, null, 'promise_id' );

    foreach ( $promises as $index => $promise ) {
      $quest = $existing[ $promise['id'] ] ?? null;
      if ( $quest && 'verified' === $quest['status'] ) {
        continue;
      }
      $values = array(
        'title'       => self::short_title( $promise['what'] ),
        'assignee_id' => $people[ $promise['by'] ],
        'accepter_id' => $people[ $promise['to'] ],
        'due_date'    => $promise['due'],
        'sort_order'  => $index,
      ) + Xophz_Compass_Xp_Hog_Rewards::quest_columns( $promise['size'] );
      if ( ! $quest ) {
        Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->insert( $t['quests'], $values + array(
          'id'         => Xophz_Compass_Xp_Sprints_Store::uuid(),
          'sprint_id'  => $sprint_id,
          'promise_id' => $promise['id'],
          'status'     => 'open',
          'created_at' => current_time( 'mysql' ),
        ) ) );
        continue;
      }
      Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->update( $t['quests'], $values + self::reopened( $quest, $values ), array( 'id' => $quest['id'] ) ) );
    }

    foreach ( array_diff_key( $existing, array_column( $promises, null, 'id' ) ) as $quest ) {
      if ( 'verified' !== $quest['status'] ) {
        Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->update( $t['quests'], array( 'status' => 'withdrawn' ), array( 'id' => $quest['id'] ) ) );
      }
    }
  }

  /** Work handed in under other words, or for someone else, has to be handed in again. */
  private static function reopened( array $quest, array $values ): array {
    $is_same = $quest['title'] === $values['title'] && (int) $quest['assignee_id'] === $values['assignee_id'] && (int) $quest['accepter_id'] === $values['accepter_id'];
    if ( 'withdrawn' !== $quest['status'] && ( $is_same || 'submitted' !== $quest['status'] ) ) {
      return array();
    }
    return array( 'status' => 'open', 'submitted_by' => 0, 'submitted_at' => null );
  }

  /** A Quest's title is shorter than a promise can be. The terms keep the full words. */
  private static function short_title( string $what ): string {
    $title = sanitize_text_field( $what );
    return mb_strlen( $title ) > 250 ? mb_substr( $title, 0, 249 ) . '…' : $title;
  }

  /** Mark an active Pact proven once every promise in force is accepted. */
  public static function prove_if_done( string $sprint_id ): bool {
    global $wpdb;
    $t      = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $counts = $wpdb->get_row(
      $wpdb->prepare( "SELECT COUNT(*) AS total, SUM( status = 'verified' ) AS done FROM {$t['quests']} WHERE sprint_id = %s AND promise_id <> '' AND status <> 'withdrawn'", $sprint_id ),
      ARRAY_A
    );
    $is_done = (int) $counts['total'] > 0 && (int) $counts['total'] === (int) $counts['done'];
    return $is_done && self::prove( $sprint_id );
  }

  /** Returns false when it was already proven, so it is only recorded once. */
  public static function prove( string $sprint_id ): bool {
    global $wpdb;
    $t       = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $changed = Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->query(
      $wpdb->prepare( "UPDATE {$t['sprints']} SET status = 'proven' WHERE id = %s AND status = 'active' AND sealed_version > 0", $sprint_id )
    ) );
    if ( $changed ) {
      Xophz_Compass_Xp_Pacts_Chronicle::append( $sprint_id, get_current_user_id(), 'proven', array() );
    }
    return $changed > 0;
  }

  /** Without promises, a Pact is proven when everyone bound by it says how it turned out was right. */
  public static function confirm_outcome( array $row, array $state ): bool {
    $id = (string) $row['id'];
    Xophz_Compass_Xp_Pacts_Chronicle::append( $id, $state['user_id'], 'outcome_confirmed', array( 'seat' => $state['seat']['seat_id'], 'version' => (int) $row['sealed_version'] ) );
    $bound     = array_column( array_filter( $state['seats'], function ( $seat ) { return ! (int) $seat['is_pending']; } ), 'seat_id' );
    $confirmed = array_merge( $state['outcomes'], array( $state['seat']['seat_id'] ) );
    if ( ! array_diff( $bound, $confirmed ) ) {
      self::prove( $id );
    }
    return true;
  }

  public static function close( array $row ): bool {
    $id = (string) $row['id'];
    Xophz_Compass_Xp_Pacts_Terms::retire_open( $row, get_current_user_id() );
    Xophz_Compass_Xp_Pacts_Terms::update_sprint( $id, array( 'status' => 'closed' ) );
    Xophz_Compass_Xp_Pacts_Chronicle::append( $id, get_current_user_id(), 'closed', array( 'version' => (int) $row['sealed_version'] ) );
    return true;
  }

  /** Stop before it is done. The Chronicle keeps who ended it and which promises were unfinished. */
  public static function end( array $row, string $reason ): bool {
    global $wpdb;
    $t          = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $id         = (string) $row['id'];
    $user_id    = get_current_user_id();
    $unfinished = $wpdb->get_col( $wpdb->prepare( "SELECT promise_id FROM {$t['quests']} WHERE sprint_id = %s AND promise_id <> '' AND status NOT IN ('verified', 'withdrawn') ORDER BY sort_order ASC", $id ) );
    Xophz_Compass_Xp_Pacts_Terms::retire_open( $row, $user_id );
    Xophz_Compass_Xp_Pacts_Terms::update_sprint( $id, array( 'status' => 'ended', 'ended_by' => $user_id, 'ended_reason' => $reason ) );
    Xophz_Compass_Xp_Pacts_Chronicle::append( $id, $user_id, 'ended', array( 'unfinished' => $unfinished, 'version' => (int) $row['sealed_version'] ) );
    return true;
  }
}
