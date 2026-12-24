<?php

/**
 * One person's agreement to one exact version of the terms. A seal is never changed or removed.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Seals {

  /**
   * Seal the offered version. The request carries the version and fingerprint the person was shown,
   * so nobody seals words they did not see. Runs inside Chronicle::transact.
   *
   * @return array{took_effect:bool}|WP_Error
   */
  public static function seal( array $row, array $state, array $params ) {
    $version     = (int) ( $params['version'] ?? 0 );
    $fingerprint = is_string( $params['fingerprint'] ?? null ) ? $params['fingerprint'] : '';
    $id          = (string) $row['id'];
    if ( self::is_repeat( $state, $version, $fingerprint, $id ) ) {
      return array( 'took_effect' => false );
    }

    $refusal    = Xophz_Compass_Xp_Pacts_Rules::refusal( $state, 'seal' );
    $is_barred  = $refusal && 'already_sealed' !== $refusal->get_error_code();
    if ( $is_barred ) {
      return $refusal;
    }
    $offered = Xophz_Compass_Xp_Pacts_Terms::get_version( $id, (int) $row['offered_version'] );
    if ( $version !== $offered['version'] || ! hash_equals( $offered['fingerprint'], $fingerprint ) ) {
      return new WP_Error( 'terms_changed', 'The terms changed since you opened them. Read them again before you seal.', array( 'status' => 409, 'current' => $offered ) );
    }
    $name = mb_substr( sanitize_text_field( is_scalar( $params['typed_name'] ?? null ) ? (string) $params['typed_name'] : '' ), 0, 191 );
    if ( '' === $name ) {
      return new WP_Error( 'missing_name', 'Type your name to seal.', array( 'status' => 400 ) );
    }
    $conflict = Xophz_Compass_Xp_Pacts_Terms::accepted_promise_error( $id, $offered['terms'] );
    if ( $conflict ) {
      return $conflict;
    }

    global $wpdb;
    $p    = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $seat = (string) $state['seat']['seat_id'];
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->insert( $p['seals'], array(
      'sprint_id'   => $id,
      'version'     => $version,
      'seat_id'     => $seat,
      'user_id'     => $state['user_id'],
      'typed_name'  => $name,
      'fingerprint' => $fingerprint,
      'sealed_at'   => gmdate( 'Y-m-d H:i:s' ),
    ) ) );
    Xophz_Compass_Xp_Pacts_Chronicle::append( $id, $state['user_id'], 'sealed', array( 'version' => $version, 'seat' => $seat, 'fingerprint' => $fingerprint ) );

    $is_agreed = self::has_every_seal( $state, $version );
    if ( $is_agreed ) {
      Xophz_Compass_Xp_Pacts_Lifecycle::take_effect( $row, $offered, $state['seats'] );
    }
    return array( 'took_effect' => $is_agreed );
  }

  /** Pressing twice, or a retry after a lost reply: the same seal, not a second one. */
  private static function is_repeat( array $state, int $version, string $fingerprint, string $sprint_id ): bool {
    $seal = $state['seat'] ? ( $state['seals'][ $version ][ $state['seat']['seat_id'] ] ?? null ) : null;
    if ( ! $seal || (int) $seal['user_id'] !== $state['user_id'] ) {
      return false;
    }
    $sealed = Xophz_Compass_Xp_Pacts_Terms::get_version( $sprint_id, $version );
    return in_array( $sealed['state'], array( 'offered', 'sealed' ), true ) && hash_equals( $sealed['fingerprint'], $fingerprint );
  }

  /**
   * Counting the seal just made, whether every seat has one. The seats are those of the terms in
   * force and of the new ones together, so nobody can be written out without agreeing to it.
   */
  private static function has_every_seal( array $state, int $version ): bool {
    foreach ( $state['seats'] as $seat ) {
      $is_mine = $seat['seat_id'] === $state['seat']['seat_id'];
      if ( ! $is_mine && ( null === $seat['user_id'] || ! isset( $state['seals'][ $version ][ $seat['seat_id'] ] ) ) ) {
        return false;
      }
    }
    return true;
  }
}
