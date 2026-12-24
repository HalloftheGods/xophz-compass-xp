<?php

/**
 * What the app reads about a Pact. It shows buttons only from `can`.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_View {

  /** @param array $state From Pacts_Rules. */
  public static function summary( array $state ): array {
    $row      = $state['row'];
    $ended_by = (int) $row['ended_by'];
    return array(
      'status'         => 'cleared' === $row['status'] ? 'closed' : (string) $row['status'],
      'kit'            => (string) $row['kit'],
      'sealed_version' => (int) $row['sealed_version'],
      'open_version'   => Xophz_Compass_Xp_Pacts_Rules::sees_open( $state ) ? (int) $state['open']['version'] : 0,
      'seats'          => self::seats( $state ),
      'flags'          => array(
        'amending' => (int) $row['sealed_version'] > 0 && (int) $row['offered_version'] > 0,
        'disputed' => $state['open_disputes'] > 0,
      ),
      'can'            => Xophz_Compass_Xp_Pacts_Rules::can( $state ),
      'ended_by'       => $ended_by,
      'ended_by_name'  => $ended_by ? Xophz_Compass_Xp_Sprints_Store::public_name( $ended_by ) : '',
      'ended_reason'   => (string) $row['ended_reason'],
      'old_sign_off'   => $row['client_signed_at'] ?: null,
    );
  }

  /** The table as people see it. `sealed` is about the offered version, or the one in force. */
  public static function seats( array $state ): array {
    $row     = $state['row'];
    $version = (int) $row['offered_version'] ?: (int) $row['sealed_version'];
    $is_lead = 'lead' === $state['role'] && ! Xophz_Compass_Xp_Pacts_Chronicle::is_finished( $row );
    return array_map( function ( $seat ) use ( $state, $row, $version, $is_lead ) {
      $user_id  = (int) $seat['user_id'];
      $seal     = $state['seals'][ $version ][ $seat['seat_id'] ] ?? null;
      $is_bound = $seal || ( (int) $row['sealed_version'] > 0 && ! (int) $seat['is_pending'] );
      return array(
        'id'         => (string) $seat['seat_id'],
        'label'      => (string) $seat['label'],
        'user_id'    => $user_id,
        'name'       => $user_id ? Xophz_Compass_Xp_Sprints_Store::public_name( $user_id ) : '',
        'is_pending' => (bool) (int) $seat['is_pending'],
        'sealed'     => null !== $seal,
        'sealed_at'  => $seal ? mysql_to_rfc3339( $seal['sealed_at'] ) . 'Z' : null,
        'typed_name' => $seal ? (string) $seal['typed_name'] : '',
        'can_clear'  => $is_lead && $user_id > 0 && ! $is_bound,
      );
    }, $state['seats'] );
  }
}
