<?php

/**
 * What each person can do with a Pact right now. The routes refuse, and the app shows buttons, from
 * the same rules, so the two cannot disagree.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Rules {

  const ACTIONS = array( 'edit_terms', 'offer', 'withdraw', 'seal', 'decline', 'invite_seat', 'propose_change', 'dispute', 'confirm_outcome', 'close', 'end', 'write_it_up' );

  /** Everything the rules look at, for one Pact and one person. */
  public static function state( array $row, int $user_id ): array {
    $role = self::rule_role( Xophz_Compass_Xp_Sprints_Access::own_role( $row, $user_id ) );
    return self::states( array( $row ), $user_id, array( $row['id'] => $role ) )[ $row['id'] ];
  }

  /** The role these rules see: people's own. An admin only ever observes, older Sprints included. */
  public static function rule_role( ?string $own_role ): string {
    return $own_role ?? ( current_user_can( 'manage_options' ) ? Xophz_Compass_Xp_Sprints_Access::OBSERVER : '' );
  }

  /**
   * The same for many Pacts, in a fixed number of queries.
   *
   * @param array<string, string> $roles The person's role on each Sprint, by Sprint id.
   * @return array<string, array> By Sprint id.
   */
  public static function states( array $rows, int $user_id, array $roles ): array {
    $states = array();
    foreach ( $rows as $row ) {
      $states[ $row['id'] ] = array(
        'row' => $row, 'user_id' => $user_id, 'role' => $roles[ $row['id'] ] ?? '', 'seats' => array(), 'seat' => null,
        'open' => null, 'sealed' => null, 'seals' => array(), 'open_disputes' => 0, 'awaiting' => 0, 'promises' => 0, 'outcomes' => array(),
      );
    }
    $ids = array_keys( array_filter( $states, function ( $s ) { return '' !== (string) $s['row']['kit']; } ) );
    if ( empty( $ids ) ) {
      return $states;
    }

    global $wpdb;
    $t     = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $p     = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $marks = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
    $fetch = function ( string $sql ) use ( $wpdb, $ids, $marks ) {
      return $wpdb->get_results( $wpdb->prepare( str_replace( '{ids}', $marks, $sql ), $ids ), ARRAY_A );
    };

    foreach ( $fetch( "SELECT * FROM {$p['seats']} WHERE sprint_id IN ({ids}) ORDER BY sort_order ASC, id ASC" ) as $seat ) {
      $states[ $seat['sprint_id'] ]['seats'][] = $seat;
      if ( null !== $seat['user_id'] && (int) $seat['user_id'] === $user_id ) {
        $states[ $seat['sprint_id'] ]['seat'] = $seat;
      }
    }
    foreach ( $fetch( "SELECT sprint_id, version, state, author_id, fingerprint, offered_at FROM {$p['terms']} WHERE sprint_id IN ({ids}) AND state IN ('draft', 'offered', 'sealed')" ) as $terms ) {
      $states[ $terms['sprint_id'] ][ 'sealed' === $terms['state'] ? 'sealed' : 'open' ] = $terms;
    }
    foreach ( $fetch( "SELECT sprint_id, version, seat_id, user_id, typed_name, sealed_at FROM {$p['seals']} WHERE sprint_id IN ({ids})" ) as $seal ) {
      $states[ $seal['sprint_id'] ]['seals'][ (int) $seal['version'] ][ $seal['seat_id'] ] = $seal;
    }
    foreach ( $fetch( "SELECT sprint_id, COUNT(*) AS n FROM {$p['disputes']} WHERE sprint_id IN ({ids}) AND state IN ('open', 'proposed') GROUP BY sprint_id" ) as $count ) {
      $states[ $count['sprint_id'] ]['open_disputes'] = (int) $count['n'];
    }
    foreach ( $fetch( "SELECT sprint_id, COUNT(*) AS n FROM {$t['sprint_ledger']} WHERE sprint_id IN ({ids}) AND confirmation = 'awaiting' GROUP BY sprint_id" ) as $count ) {
      $states[ $count['sprint_id'] ]['awaiting'] = (int) $count['n'];
    }
    foreach ( $fetch( "SELECT sprint_id, COUNT(*) AS n FROM {$t['quests']} WHERE sprint_id IN ({ids}) AND promise_id <> '' AND status <> 'withdrawn' GROUP BY sprint_id" ) as $count ) {
      $states[ $count['sprint_id'] ]['promises'] = (int) $count['n'];
    }
    foreach ( $fetch( "SELECT sprint_id, actor_id, payload_json FROM {$p['events']} WHERE sprint_id IN ({ids}) AND type = 'outcome_confirmed'" ) as $event ) {
      $payload = json_decode( (string) $event['payload_json'], true );
      if ( (int) ( $payload['version'] ?? 0 ) === (int) $states[ $event['sprint_id'] ]['row']['sealed_version'] ) {
        $states[ $event['sprint_id'] ]['outcomes'][] = (string) $payload['seat'];
      }
    }
    return $states;
  }

  /** @return string[] The actions this person can take now. */
  public static function can( array $state ): array {
    return array_values( array_filter( self::ACTIONS, function ( $action ) use ( $state ) {
      return null === self::refusal( $state, $action );
    } ) );
  }

  /** Why this person cannot take the action now, or null when they can. */
  public static function refusal( array $state, string $action ): ?WP_Error {
    $is_pact = '' !== (string) $state['row']['kit'];
    if ( 'write_it_up' === $action ) {
      return self::first( array(
        array( 'lead' !== $state['role'], self::forbidden() ),
        array( $is_pact || ! in_array( $state['row']['status'], array( 'active', 'draft' ), true ), self::conflict( 'already_written_up', 'This already has terms, or is finished.' ) ),
      ) );
    }
    if ( ! $is_pact ) {
      return self::conflict( 'no_terms', 'This has no written terms yet.' );
    }
    if ( Xophz_Compass_Xp_Pacts_Chronicle::is_finished( $state['row'] ) ) {
      return Xophz_Compass_Xp_Pacts_Chronicle::finished_error();
    }
    return self::{"refuse_{$action}"}( $state );
  }

  /** The first refusal whose condition is true. */
  private static function first( array $checks ): ?WP_Error {
    foreach ( $checks as list( $is_refused, $error ) ) {
      if ( $is_refused ) {
        return $error;
      }
    }
    return null;
  }

  private static function forbidden( string $message = 'Your role in this Pact cannot do that.' ): WP_Error {
    return new WP_Error( 'forbidden', $message, array( 'status' => 403 ) );
  }

  private static function conflict( string $code, string $message ): WP_Error {
    return new WP_Error( $code, $message, array( 'status' => 409 ) );
  }

  public static function is_sealed( array $state ): bool {
    return (int) $state['row']['sealed_version'] > 0;
  }

  /** Seated in the version in force, so bound by it and able to act on it. */
  public static function is_party( array $state ): bool {
    return self::is_sealed( $state ) && $state['seat'] && ! (int) $state['seat']['is_pending'];
  }

  /** Whether this person may change or take back the open version: whoever wrote it, or the lead. */
  private static function manages_open( array $state ): bool {
    return 'lead' === $state['role'] || ( $state['open'] && (int) $state['open']['author_id'] === $state['user_id'] && $state['seat'] );
  }

  private static function my_seal( array $state ): ?array {
    $version = (int) $state['row']['offered_version'];
    return $state['seat'] ? ( $state['seals'][ $version ][ $state['seat']['seat_id'] ] ?? null ) : null;
  }

  private static function refuse_edit_terms( array $state ): ?WP_Error {
    return self::first( array(
      array( 'lead' !== $state['role'], self::forbidden() ),
      array( self::is_sealed( $state ), self::conflict( 'pact_sealed', 'These terms are sealed. Propose a change instead.' ) ),
    ) );
  }

  private static function refuse_propose_change( array $state ): ?WP_Error {
    return self::first( array(
      array( ! self::is_sealed( $state ), self::conflict( 'not_sealed', 'These terms are not sealed yet.' ) ),
      array( ! self::is_party( $state ), self::forbidden( 'Only someone with a seat can propose a change.' ) ),
      array( $state['open'] && ! self::manages_open( $state ), self::conflict( 'version_open', 'Another change is already open. It has to be sealed or withdrawn first.' ) ),
    ) );
  }

  private static function refuse_offer( array $state ): ?WP_Error {
    return self::first( array(
      array( ! self::manages_open( $state ), self::forbidden() ),
      array( 'draft' !== ( $state['open']['state'] ?? '' ), self::conflict( 'nothing_to_offer', 'There is no draft to offer.' ) ),
    ) );
  }

  private static function refuse_withdraw( array $state ): ?WP_Error {
    $can_withdraw = self::is_sealed( $state ) ? array( 'draft', 'offered' ) : array( 'offered' );
    return self::first( array(
      array( ! self::manages_open( $state ), self::forbidden() ),
      array( ! in_array( $state['open']['state'] ?? '', $can_withdraw, true ), self::conflict( 'nothing_to_withdraw', 'There is no offer to take back.' ) ),
    ) );
  }

  private static function refuse_seal( array $state ): ?WP_Error {
    return self::first( array(
      array( ! $state['seat'], self::forbidden( 'Only the person in a seat can seal for it.' ) ),
      array( ! (int) $state['row']['offered_version'], self::conflict( 'nothing_offered', 'There are no terms waiting for a seal.' ) ),
      array( null !== self::my_seal( $state ), self::conflict( 'already_sealed', 'You have already sealed these terms.' ) ),
    ) );
  }

  /** Until the last seal, anyone at the table can still say no, even after sealing. */
  private static function refuse_decline( array $state ): ?WP_Error {
    return self::first( array(
      array( ! $state['seat'], self::forbidden( 'Only someone with a seat can decline.' ) ),
      array( ! (int) $state['row']['offered_version'], self::conflict( 'nothing_offered', 'There are no terms to decline.' ) ),
    ) );
  }

  private static function refuse_invite_seat( array $state ): ?WP_Error {
    return self::first( array(
      array( 'lead' !== $state['role'], self::forbidden() ),
      array( ! in_array( null, array_column( $state['seats'], 'user_id' ), true ), self::conflict( 'seat_taken', 'Every seat is taken.' ) ),
    ) );
  }

  private static function refuse_dispute( array $state ): ?WP_Error {
    return self::first( array(
      array( ! self::is_sealed( $state ), self::conflict( 'not_sealed', 'These terms are not sealed yet.' ) ),
      array( ! self::is_party( $state ), self::forbidden( 'Only someone with a seat can do that.' ) ),
    ) );
  }

  private static function refuse_confirm_outcome( array $state ): ?WP_Error {
    return self::refuse_dispute( $state ) ?? self::first( array(
      array( $state['promises'] > 0, self::conflict( 'has_promises', 'This Pact is proven by accepting its promises.' ) ),
      array( 'active' !== $state['row']['status'], self::conflict( 'already_proven', 'The outcome is already confirmed.' ) ),
      array( in_array( $state['seat']['seat_id'], $state['outcomes'], true ), self::conflict( 'already_confirmed', 'You have already confirmed the outcome.' ) ),
    ) );
  }

  private static function refuse_close( array $state ): ?WP_Error {
    return self::first( array(
      array( 'lead' !== $state['role'], self::forbidden() ),
      array( 'proven' !== $state['row']['status'], self::conflict( 'not_proven', 'A Pact closes once everything promised is accepted.' ) ),
      array( $state['open_disputes'] > 0, self::conflict( 'dispute_open', 'A dispute is still open.' ) ),
      array( $state['awaiting'] > 0, self::conflict( 'entries_awaiting', 'A money entry is still waiting to be confirmed.' ) ),
    ) );
  }

  /** Anyone bound by a Pact can leave it. Before it is sealed, the lead can drop the draft. */
  private static function refuse_end( array $state ): ?WP_Error {
    return self::is_sealed( $state )
      ? self::first( array( array( ! self::is_party( $state ), self::forbidden( 'Only someone with a seat can end a Pact.' ) ) ) )
      : self::first( array( array( 'lead' !== $state['role'], self::forbidden() ) ) );
  }

  /** Whether the viewer can read the open version. Until it is offered, only the table and leads can. */
  public static function sees_open( array $state ): bool {
    return $state['open'] && ( 'offered' === $state['open']['state'] || $state['seat'] || in_array( $state['role'], array( 'lead', 'observer' ), true ) );
  }
}
