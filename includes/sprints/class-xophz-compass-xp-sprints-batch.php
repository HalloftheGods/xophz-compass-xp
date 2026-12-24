<?php

/**
 * Loads everything a list of Sprints needs in a fixed number of queries, however many there are.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Sprints_Batch {

  const CHECKINS_SHOWN = 20;

  /**
   * @param array $rows hog_sprints rows.
   * @return array<string, array> By Sprint id: realm, members, quests, ledger, checkins, member_role,
   *                              role, pact (the state Pacts_Rules reads) and people (by user id).
   */
  public static function load( array $rows, int $viewer_id ): array {
    if ( empty( $rows ) ) {
      return array();
    }
    global $wpdb;
    $t      = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $ids    = array_map( 'strval', array_column( $rows, 'id' ) );
    $realms = Xophz_Compass_Xp_Sprints_Store::get_realms( array_column( $rows, 'realm_id' ) );
    $sets   = array(
      'members'  => self::grouped( "SELECT * FROM {$t['sprint_members']} WHERE sprint_id IN ({ids}) ORDER BY joined_at ASC", $ids ),
      'quests'   => self::grouped( "SELECT * FROM {$t['quests']} WHERE sprint_id IN ({ids}) ORDER BY sort_order ASC, created_at ASC", $ids ),
      'ledger'   => self::grouped( "SELECT * FROM {$t['sprint_ledger']} WHERE sprint_id IN ({ids}) ORDER BY created_at DESC", $ids ),
      'checkins' => self::latest_checkins( $ids ),
    );

    $found = array();
    $roles = array();
    foreach ( $rows as $row ) {
      $id          = (string) $row['id'];
      $realm       = $realms[ $row['realm_id'] ] ?? null;
      $member_role = array_column( $sets['members'][ $id ] ?? array(), 'role', 'user_id' )[ $viewer_id ] ?? null;
      $own_role    = $member_role ?? ( $realm && (int) $realm['owner_id'] === $viewer_id ? 'lead' : null );
      // Callers gate on membership first; a stranger who still reaches here is shown as a guest.
      $outside     = current_user_can( 'manage_options' ) ? Xophz_Compass_Xp_Sprints_Access::admin_role( $row ) : 'client_guest';
      $roles[ $id ] = Xophz_Compass_Xp_Pacts_Rules::rule_role( $own_role );
      $found[ $id ] = array( 'realm' => $realm, 'member_role' => $member_role, 'role' => $own_role ?? $outside );
      foreach ( $sets as $name => $by_id ) {
        $found[ $id ][ $name ] = $by_id[ $id ] ?? array();
      }
    }

    $states = Xophz_Compass_Xp_Pacts_Rules::states( $rows, $viewer_id, $roles );
    $people = self::people( $sets['members'], $states );
    foreach ( $found as $id => $context ) {
      $found[ $id ] = $context + array( 'pact' => $states[ $id ], 'people' => $people );
    }
    return $found;
  }

  private static function grouped( string $sql, array $ids ): array {
    global $wpdb;
    $marks  = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
    $groups = array();
    foreach ( $wpdb->get_results( $wpdb->prepare( str_replace( '{ids}', $marks, $sql ), $ids ), ARRAY_A ) as $row ) {
      $groups[ $row['sprint_id'] ][] = $row;
    }
    return $groups;
  }

  /** Each Sprint's newest check-ins, in one query. */
  private static function latest_checkins( array $ids ): array {
    global $wpdb;
    $t      = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $one    = "( SELECT * FROM {$t['sprint_checkins']} WHERE sprint_id = %s ORDER BY created_at DESC LIMIT " . self::CHECKINS_SHOWN . ' )';
    $sql    = implode( ' UNION ALL ', array_fill( 0, count( $ids ), $one ) ) . ' ORDER BY created_at DESC';
    $groups = array();
    foreach ( $wpdb->get_results( $wpdb->prepare( $sql, $ids ), ARRAY_A ) as $row ) {
      $groups[ $row['sprint_id'] ][] = $row;
    }
    return $groups;
  }

  /** Name, picture and load of each roster member, worked out once per person. */
  private static function people( array $members, array $states ): array {
    $on_roster = array_map( 'intval', array_column( array_merge( ...array_values( $members ) ?: array( array() ) ), 'user_id' ) );
    $seated    = array();
    foreach ( $states as $state ) {
      $seated = array_merge( $seated, array_map( 'intval', array_column( $state['seats'], 'user_id' ) ) );
    }
    cache_users( array_values( array_unique( array_filter( array_merge( $on_roster, $seated ) ) ) ) );

    $people = array();
    foreach ( array_unique( $on_roster ) as $user_id ) {
      $people[ $user_id ] = array(
        'name'       => Xophz_Compass_Xp_Sprints_Store::public_name( $user_id ),
        'avatar_url' => (string) get_avatar_url( $user_id, array( 'size' => 64 ) ),
        'ap_used'    => Xophz_Compass_Xp_Sprints_Store::get_user_weekly_ap( $user_id ),
      );
    }
    return $people;
  }
}
