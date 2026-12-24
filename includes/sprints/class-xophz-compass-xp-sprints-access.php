<?php

/**
 * Who may do what on a Hall of the Gods Sprint.
 *
 * A viewer's role comes from the sprint_members table; the owner of the Sprint's Realm acts as lead.
 * Site admins act as lead on a Sprint without terms, and only observe a Pact. Anyone with no role is a stranger to the Sprint: the REST layer answers them
 * 404 so a Sprint's existence never leaks across Realms.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Sprints_Access {

  const ROLES = array( 'lead', 'member', 'client_guest' );

  /** A site admin reading a Pact they are not part of. */
  const OBSERVER = 'observer';

  /** Roles that keep a Sprint's money ledger. */
  const LEDGER_ROLES = array( 'lead', 'client_guest' );

  /** Quest statuses whose work can be submitted. */
  const SUBMITTABLE = array( 'open', 'in_progress' );

  /**
   * The viewer's role on a Sprint, or null when they are not part of it.
   */
  public static function viewer_role( array $sprint_row, int $user_id ): ?string {
    if ( $user_id <= 0 ) {
      return null;
    }
    return self::own_role( $sprint_row, $user_id ) ?? ( current_user_can( 'manage_options' ) ? self::admin_role( $sprint_row ) : null );
  }

  /** The role they hold themselves, on the roster or as the Realm's owner. */
  public static function own_role( array $sprint_row, int $user_id ): ?string {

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
    return $realm && (int) $realm['owner_id'] === $user_id ? 'lead' : null;
  }

  /** What a site admin who is not part of the Sprint is. Nobody acts in a Pact on others' behalf. */
  public static function admin_role( array $sprint_row ): string {
    return '' === (string) $sprint_row['kit'] ? 'lead' : self::OBSERVER;
  }

  /** Whether the user has a row in the Sprint's roster (any role). */
  public static function is_member( string $sprint_id, int $user_id ): bool {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
    return (bool) $wpdb->get_var(
      $wpdb->prepare( "SELECT 1 FROM {$t['sprint_members']} WHERE sprint_id = %s AND user_id = %d", $sprint_id, $user_id )
    );
  }

  /** Whether this is the user's own work, which they can never accept or send back themselves. */
  public static function is_own_quest( array $quest, int $user_id ): bool {
    return in_array( $user_id, array( (int) $quest['assignee_id'], (int) $quest['submitted_by'] ), true );
  }

  /**
   * Whether the user does the work on a Quest: a lead or member who has it, or could take it. A
   * promise is only ever kept by the person who made it, whatever their role.
   */
  public static function works_on_quest( array $quest, int $user_id, string $role ): bool {
    if ( '' !== $quest['promise_id'] ) {
      return $user_id > 0 && (int) $quest['assignee_id'] === $user_id;
    }
    return in_array( $role, array( 'lead', 'member' ), true )
      && in_array( (int) $quest['assignee_id'], array( 0, $user_id ), true );
  }

  /** Whether the user can say the work is right: whoever a promise was made to, or anyone on the roster. */
  public static function reviews_quest( array $quest, int $user_id, string $role ): bool {
    return '' !== $quest['promise_id'] ? (int) $quest['accepter_id'] === $user_id : in_array( $role, self::ROLES, true );
  }

  /** Bound by the terms in force: seated in them, not only in a change still being agreed. */
  public static function is_party( array $sprint_row, int $user_id ): bool {
    return 'party' === self::seat_standing( $sprint_row, $user_id );
  }

  /** 'unsealed' when no terms are in force; otherwise 'party' or 'outsider'. */
  public static function seat_standing( array $sprint_row, int $user_id ): string {
    if ( (int) $sprint_row['sealed_version'] <= 0 ) {
      return 'unsealed';
    }
    global $wpdb;
    $p = Xophz_Compass_Xp_Pacts_Schema::table_names();
    return $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$p['seats']} WHERE sprint_id = %s AND user_id = %d AND is_pending = 0", $sprint_row['id'], $user_id ) ) ? 'party' : 'outsider';
  }

  /** Whether they can see the money: whoever keeps the ledger or is bound by the terms, the Realm's owner and site admins. */
  public static function sees_ledger( ?array $realm, int $user_id, string $role, bool $is_party ): bool {
    return $is_party
      || in_array( $role, self::LEDGER_ROLES, true )
      || ( $realm && (int) $realm['owner_id'] === $user_id )
      || current_user_can( 'manage_options' );
  }

  /** Finished by the only person on the roster. False for Quests verified before this was recorded. */
  public static function is_self_accepted( array $quest ): bool {
    $accepted_by = (int) $quest['accepted_by'];
    return 'verified' === $quest['status'] && $accepted_by > 0 && $accepted_by === (int) $quest['submitted_by'];
  }

  /**
   * What the viewer can do with a Quest right now. The Quest routes apply the same rules.
   *
   * @return array{submit:bool, accept:bool, send_back:bool}
   */
  public static function quest_actions( array $quest, int $user_id, string $role ): array {
    $can_review = 'submitted' === $quest['status'] && ! self::is_own_quest( $quest, $user_id ) && self::reviews_quest( $quest, $user_id, $role );
    return array(
      'submit'    => in_array( $quest['status'], self::SUBMITTABLE, true ) && self::works_on_quest( $quest, $user_id, $role ),
      'accept'    => $can_review,
      'send_back' => $can_review,
    );
  }

  /**
   * Whether someone besides the user can see the Sprint's money, so could confirm an entry: a lead
   * or client on the roster, or the Realm owner. Site admins do not count. Sealed terms always have a
   * second seat.
   */
  public static function other_ledger_viewer_exists( array $sprint_row, int $user_id ): bool {
    if ( (int) $sprint_row['sealed_version'] > 0 ) {
      return true;
    }
    $realm    = Xophz_Compass_Xp_Sprints_Store::get_realm( (string) $sprint_row['realm_id'] );
    $owner_id = $realm ? (int) $realm['owner_id'] : 0;
    if ( $owner_id > 0 && $owner_id !== $user_id ) {
      return true;
    }

    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
    return (bool) $wpdb->get_var(
      $wpdb->prepare(
        "SELECT 1 FROM {$t['sprint_members']} WHERE sprint_id = %s AND user_id <> %d AND role IN ('lead', 'client_guest') LIMIT 1",
        (string) $sprint_row['id'],
        $user_id
      )
    );
  }

  /**
   * Whether the viewer can confirm this money entry right now: it waits, and someone else made it.
   * Once terms are sealed, only the people bound by them can.
   */
  public static function can_confirm_entry( array $entry, int $user_id, string $role, string $standing ): bool {
    return 'awaiting' === $entry['confirmation']
      && (int) $entry['created_by'] !== $user_id
      && ( 'unsealed' === $standing ? in_array( $role, self::LEDGER_ROLES, true ) : 'party' === $standing );
  }

  /**
   * Load a Sprint and check the current user holds one of the allowed roles.
   *
   * @param string   $sprint_id Sprint id from the route.
   * @param string[] $allowed   Roles that may act; empty means any role, observers included, so only for reading.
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
