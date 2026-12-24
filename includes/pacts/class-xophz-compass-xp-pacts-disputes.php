<?php

/**
 * Disagreements about a promise, a money entry or the whole Pact. We do not judge who is right: a
 * dispute ends when whoever raised it takes it back, or when someone writes a resolution and a
 * different person at the table accepts it. Whoever raised it is always one of those two.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Disputes {

  const SUBJECTS = array( 'promise', 'ledger', 'pact' );
  const MAX_TEXT = 2000;

  /** What this person can do with a dispute now. The routes apply the same rules. */
  public static function actions( array $dispute, int $user_id, bool $is_party ): array {
    $is_open = $is_party && in_array( $dispute['state'], array( 'open', 'proposed' ), true );
    if ( ! $is_open ) {
      return array();
    }
    $actions = array( 'propose' );
    if ( null === self::refuse_accept( $dispute, $user_id ) ) {
      $actions[] = 'accept';
    }
    if ( (int) $dispute['opened_by'] === $user_id ) {
      $actions[] = 'withdraw';
    }
    return $actions;
  }

  private static function refuse_accept( array $dispute, int $user_id ): ?WP_Error {
    if ( 'proposed' !== $dispute['state'] ) {
      return new WP_Error( 'no_resolution', 'Nobody has written a resolution yet.', array( 'status' => 409 ) );
    }
    if ( (int) $dispute['proposed_by'] === $user_id ) {
      return new WP_Error( 'own_resolution', 'Someone else has to accept what you wrote.', array( 'status' => 403 ) );
    }
    $includes_opener = in_array( (int) $dispute['opened_by'], array( $user_id, (int) $dispute['proposed_by'] ), true );
    return $includes_opener ? null : new WP_Error( 'forbidden', 'The person who raised this has to agree to the resolution.', array( 'status' => 403 ) );
  }

  public static function resolution_hash( string $resolution ): string {
    return '' === $resolution ? '' : hash( 'sha256', $resolution );
  }

  // The methods below run inside Chronicle::transact, for someone seated in the terms in force.

  public static function open( string $sprint_id, int $user_id, array $params ) {
    $type       = is_string( $params['subject_type'] ?? null ) ? $params['subject_type'] : '';
    $subject_id = 'pact' === $type || ! is_string( $params['subject_id'] ?? null ) ? '' : $params['subject_id'];
    $reason     = self::text( $params['reason'] ?? '' );
    if ( ! in_array( $type, self::SUBJECTS, true ) ) {
      return new WP_Error( 'invalid_subject', 'A dispute is about a promise, a money entry or the whole Pact.', array( 'status' => 400 ) );
    }
    if ( '' === $reason ) {
      return new WP_Error( 'missing_reason', 'Say what the problem is.', array( 'status' => 400 ) );
    }
    if ( 'pact' !== $type && ! self::subject_exists( $sprint_id, $type, $subject_id ) ) {
      return new WP_Error( 'subject_not_found', 'That is not part of this Pact.', array( 'status' => 404 ) );
    }

    global $wpdb;
    $p  = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $id = Xophz_Compass_Xp_Sprints_Store::uuid();
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->insert( $p['disputes'], array(
      'id'           => $id,
      'sprint_id'    => $sprint_id,
      'subject_type' => $type,
      'subject_id'   => $subject_id,
      'opened_by'    => $user_id,
      'reason'       => $reason,
      'resolution'   => '',
      'created_at'   => gmdate( 'Y-m-d H:i:s' ),
    ) ) );
    Xophz_Compass_Xp_Pacts_Chronicle::append( $sprint_id, $user_id, 'dispute_opened', array( 'dispute' => $id, 'subject_type' => $type, 'subject' => $subject_id ) );
    return true;
  }

  private static function subject_exists( string $sprint_id, string $type, string $subject_id ): bool {
    global $wpdb;
    $t   = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sql = 'promise' === $type
      ? "SELECT 1 FROM {$t['quests']} WHERE sprint_id = %s AND id = %s AND promise_id <> ''"
      : "SELECT 1 FROM {$t['sprint_ledger']} WHERE sprint_id = %s AND id = %s";
    return (bool) $wpdb->get_var( $wpdb->prepare( $sql, $sprint_id, $subject_id ) );
  }

  /** Do one of propose, accept or withdraw. */
  public static function act( string $sprint_id, string $dispute_id, int $user_id, string $action, array $params ) {
    global $wpdb;
    $p       = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $dispute = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p['disputes']} WHERE sprint_id = %s AND id = %s", $sprint_id, $dispute_id ), ARRAY_A );
    if ( ! $dispute ) {
      return new WP_Error( 'dispute_not_found', 'Dispute not found.', array( 'status' => 404 ) );
    }
    if ( ! in_array( $dispute['state'], array( 'open', 'proposed' ), true ) ) {
      return new WP_Error( 'dispute_settled', 'This dispute is already settled.', array( 'status' => 409 ) );
    }
    return self::{$action}( $dispute, $user_id, $params );
  }

  private static function propose( array $dispute, int $user_id, array $params ) {
    $resolution = self::text( $params['resolution'] ?? '' );
    if ( '' === $resolution ) {
      return new WP_Error( 'missing_resolution', 'Write how this gets settled.', array( 'status' => 400 ) );
    }
    return self::save( $dispute, $user_id, 'resolution_proposed', array( 'state' => 'proposed', 'resolution' => $resolution, 'proposed_by' => $user_id ), array( 'resolution' => self::resolution_hash( $resolution ) ) );
  }

  /** The request names the exact resolution read, so nobody accepts one rewritten meanwhile. */
  private static function accept( array $dispute, int $user_id, array $params ) {
    $refusal = self::refuse_accept( $dispute, $user_id );
    if ( $refusal ) {
      return $refusal;
    }
    $hash = self::resolution_hash( (string) $dispute['resolution'] );
    if ( ( $params['resolution_hash'] ?? '' ) !== $hash ) {
      return new WP_Error( 'resolution_changed', 'The resolution changed since you read it.', array( 'status' => 409 ) );
    }
    return self::save( $dispute, $user_id, 'dispute_resolved', array( 'state' => 'resolved', 'accepted_by' => $user_id, 'settled_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'resolution' => $hash ) );
  }

  private static function withdraw( array $dispute, int $user_id ) {
    if ( (int) $dispute['opened_by'] !== $user_id ) {
      return new WP_Error( 'forbidden', 'Only the person who raised this can take it back.', array( 'status' => 403 ) );
    }
    return self::save( $dispute, $user_id, 'dispute_withdrawn', array( 'state' => 'withdrawn', 'settled_at' => gmdate( 'Y-m-d H:i:s' ) ) );
  }

  private static function save( array $dispute, int $user_id, string $event, array $changes, array $payload = array() ): bool {
    global $wpdb;
    $p = Xophz_Compass_Xp_Pacts_Schema::table_names();
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->update( $p['disputes'], $changes, array( 'id' => $dispute['id'] ) ) );
    Xophz_Compass_Xp_Pacts_Chronicle::append( (string) $dispute['sprint_id'], $user_id, $event, array( 'dispute' => $dispute['id'] ) + $payload );
    return true;
  }

  private static function text( $value ): string {
    return mb_substr( trim( sanitize_textarea_field( is_scalar( $value ) ? (string) $value : '' ) ), 0, self::MAX_TEXT );
  }

  /** Newest first, with what the viewer can do about each. */
  public static function list( string $sprint_id, int $viewer_id, bool $is_party ): array {
    global $wpdb;
    $p    = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p['disputes']} WHERE sprint_id = %s ORDER BY n DESC", $sprint_id ), ARRAY_A );
    return array_map( function ( $row ) use ( $viewer_id, $is_party ) {
      $proposer = (int) $row['proposed_by'];
      return array(
        'id'              => (string) $row['id'],
        'subject_type'    => (string) $row['subject_type'],
        'subject_id'      => (string) $row['subject_id'],
        'opened_by'       => (int) $row['opened_by'],
        'opener'          => Xophz_Compass_Xp_Sprints_Store::public_name( (int) $row['opened_by'] ),
        'reason'          => (string) $row['reason'],
        'resolution'      => (string) $row['resolution'],
        'resolution_hash' => self::resolution_hash( (string) $row['resolution'] ),
        'proposed_by'     => $proposer,
        'proposer'        => $proposer ? Xophz_Compass_Xp_Sprints_Store::public_name( $proposer ) : '',
        'state'           => (string) $row['state'],
        'can'             => self::actions( $row, $viewer_id, $is_party ),
        'created_at'      => mysql_to_rfc3339( $row['created_at'] ) . 'Z',
      );
    }, $rows );
  }
}
