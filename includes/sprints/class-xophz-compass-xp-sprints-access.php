<?php

/**
 * Who may do what on a Hall of the Gods Sprint.
 *
 * A viewer's role comes from the sprint_members table; the owner of the Sprint's Realm and site
 * admins act as lead. Anyone with no role is a stranger to the Sprint: the REST layer answers them
 * 404 so a Sprint's existence never leaks across Realms.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Sprints_Access {

  const ROLES = array( 'lead', 'member', 'client_guest' );

  /**
   * The viewer's role on a Sprint, or null when they are not part of it.
   */
  public static function viewer_role( array $sprint_row, int $user_id ): ?string {
    if ( $user_id <= 0 ) {
      return null;
    }

    global $wpdb;
    $t    = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $role = $wpdb->get_var(
      $wpdb->prepare(
        "SELECT role FROM {$t['sprint_members']} WHERE sprint_id = %s AND user_id = %d",
        (string) $sprint_row['id'],
        $user_id
      )
    );
    if ( is_string( $role ) && in_array( $role, self::ROLES, true ) ) {
      return $role;
    }

    $realm = Xophz_Compass_Xp_Sprints_Store::get_realm( (string) $sprint_row['realm_id'] );
    if ( $realm && (int) $realm['owner_id'] === $user_id ) {
      return 'lead';
    }

    return current_user_can( 'manage_options' ) ? 'lead' : null;
  }

  /** Whether the user has a row in the Sprint's roster (any role). */
  public static function is_member( string $sprint_id, int $user_id ): bool {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
    return (bool) $wpdb->get_var(
      $wpdb->prepare( "SELECT 1 FROM {$t['sprint_members']} WHERE sprint_id = %s AND user_id = %d", $sprint_id, $user_id )
    );
  }

  /**
   * Load a Sprint and check the current user holds one of the allowed roles.
   *
   * @param string   $sprint_id Sprint id from the route.
   * @param string[] $allowed   Roles that may act; empty means any role on the Sprint.
   * @return array{row: array, role: string}|WP_Error
   */
  public static function require_role( string $sprint_id, array $allowed = array() ) {
    $row  = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $sprint_id );
    $role = $row ? self::viewer_role( $row, get_current_user_id() ) : null;

    if ( ! $row || null === $role ) {
      return new WP_Error( 'not_found', 'Sprint not found.', array( 'status' => 404 ) );
    }
    if ( ! empty( $allowed ) && ! in_array( $role, $allowed, true ) ) {
      return new WP_Error( 'forbidden', 'Your role on this Sprint cannot do that.', array( 'status' => 403 ) );
    }

    return array( 'row' => $row, 'role' => $role );
  }
}
