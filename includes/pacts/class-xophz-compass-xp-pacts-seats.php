<?php

/**
 * Who sits at a Pact's table. The rows are the seats of the version in force plus those of the one
 * being written; the second kind are `is_pending` and give no rights until everyone has sealed.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Seats {

  /** @return array<int, array> Seat rows in table order. */
  public static function rows( string $sprint_id ): array {
    global $wpdb;
    $p = Xophz_Compass_Xp_Pacts_Schema::table_names();
    return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p['seats']} WHERE sprint_id = %s ORDER BY sort_order ASC, id ASC", $sprint_id ), ARRAY_A );
  }

  public static function get( string $sprint_id, string $seat_id ): ?array {
    return array_column( self::rows( $sprint_id ), null, 'seat_id' )[ $seat_id ] ?? null;
  }

  public static function of_user( string $sprint_id, int $user_id ): ?string {
    global $wpdb;
    $p = Xophz_Compass_Xp_Pacts_Schema::table_names();
    return $wpdb->get_var( $wpdb->prepare( "SELECT seat_id FROM {$p['seats']} WHERE sprint_id = %s AND user_id = %d", $sprint_id, $user_id ) );
  }

  public static function not_found_error(): WP_Error {
    return new WP_Error( 'seat_not_found', 'That seat is not part of this Pact.', array( 'status' => 404 ) );
  }

  public static function taken_error(): WP_Error {
    return new WP_Error( 'seat_taken', 'Someone already has that seat.', array( 'status' => 409 ) );
  }

  // The methods below run inside Chronicle::transact.

  /** Give an empty seat to someone who holds none here. Sitting down seals nothing. */
  public static function seat_user( string $sprint_id, string $seat_id, int $user_id, int $actor_id ) {
    global $wpdb;
    $p    = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $seat = self::get( $sprint_id, $seat_id );
    if ( ! $seat ) {
      return self::not_found_error();
    }
    if ( null !== $seat['user_id'] ) {
      return self::taken_error();
    }
    if ( null !== self::of_user( $sprint_id, $user_id ) ) {
      return new WP_Error( 'already_seated', 'You already have a seat in this Pact.', array( 'status' => 409 ) );
    }
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->update( $p['seats'], array( 'user_id' => $user_id, 'seated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $seat['id'] ) ) );
    Xophz_Compass_Xp_Pacts_Chronicle::append( $sprint_id, $actor_id, 'seated', array( 'seat' => $seat_id, 'user_id' => $user_id ) );
    return true;
  }

  /** Empty a seat whose person has not sealed the terms now offered or in force. */
  public static function clear( array $row, string $seat_id, int $actor_id ) {
    $sprint_id = (string) $row['id'];
    $seat      = self::get( $sprint_id, $seat_id );
    if ( ! $seat ) {
      return self::not_found_error();
    }
    if ( null === $seat['user_id'] ) {
      return new WP_Error( 'seat_empty', 'That seat is already empty.', array( 'status' => 409 ) );
    }
    if ( self::is_bound( $row, $seat ) ) {
      return new WP_Error( 'seat_sealed', 'This person has sealed. Changing who holds the seat needs new terms that everyone seals.', array( 'status' => 409 ) );
    }
    self::empty_seat( $seat, $actor_id );
    return true;
  }

  /** Whether the seat's person has sealed the version in force or the one now offered. */
  public static function is_bound( array $row, array $seat ): bool {
    global $wpdb;
    $p             = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $is_in_force   = (int) $row['sealed_version'] > 0 && ! (int) $seat['is_pending'];
    return $is_in_force || (bool) $wpdb->get_var(
      $wpdb->prepare( "SELECT 1 FROM {$p['seals']} WHERE sprint_id = %s AND version = %d AND seat_id = %s", $row['id'], (int) $row['offered_version'], $seat['seat_id'] )
    );
  }

  private static function empty_seat( array $seat, int $actor_id ): void {
    global $wpdb;
    $p = Xophz_Compass_Xp_Pacts_Schema::table_names();
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->query( $wpdb->prepare( "UPDATE {$p['seats']} SET user_id = NULL, seated_at = NULL WHERE id = %d", $seat['id'] ) ) );
    Xophz_Compass_Xp_Pacts_Chronicle::append( (string) $seat['sprint_id'], $actor_id, 'seat_cleared', array( 'seat' => $seat['seat_id'], 'user_id' => (int) $seat['user_id'] ) );
  }

  /** Make the rows match the version in force plus the open one, keeping whoever sits in them. */
  public static function sync( string $sprint_id, ?array $sealed_terms, ?array $open_terms ): void {
    global $wpdb;
    $p        = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $in_force = array_column( $sealed_terms['seats'] ?? array(), 'label', 'id' );
    $wanted   = $in_force + array_column( $open_terms['seats'] ?? array(), 'label', 'id' );
    $existing = array_column( self::rows( $sprint_id ), null, 'seat_id' );

    foreach ( array_diff_key( $existing, $wanted ) as $seat ) {
      if ( null !== $seat['user_id'] ) {
        self::empty_seat( $seat, get_current_user_id() );
      }
      Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->delete( $p['seats'], array( 'id' => $seat['id'] ) ) );
    }

    $order = 0;
    foreach ( $wanted as $seat_id => $label ) {
      $values = array( 'label' => $label, 'sort_order' => $order++, 'is_pending' => $sealed_terms && ! isset( $in_force[ $seat_id ] ) ? 1 : 0 );
      $saved  = isset( $existing[ $seat_id ] )
        ? $wpdb->update( $p['seats'], $values, array( 'id' => $existing[ $seat_id ]['id'] ) )
        : $wpdb->insert( $p['seats'], $values + array( 'sprint_id' => $sprint_id, 'seat_id' => (string) $seat_id ) );
      Xophz_Compass_Xp_Pacts_Chronicle::must( $saved );
    }
  }
}
