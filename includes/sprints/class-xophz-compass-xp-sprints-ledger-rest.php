<?php

/**
 * REST API endpoints for a Sprint's money ledger under /xp/v1/sprints/{id}/ledger. An entry the other
 * side can see waits for them to confirm it before it counts. Entries are never edited or deleted: a
 * mistake is put right by a second entry that reverses it, which also has to be confirmed.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Sprints_Ledger_Rest {

  const REST_NAMESPACE = 'xp/v1';

  private $plugin_name;
  private $version;

  public $action_hooks = array(
    'rest_api_init' => 'register_routes',
  );

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public function register_routes(): void {
    $ledger = '/sprints/(?P<id>[a-zA-Z0-9_-]+)/ledger';
    $routes = array(
      $ledger                                         => 'rest_add_ledger_entry',
      $ledger . '/(?P<eid>[a-zA-Z0-9_-]+)/confirm'    => 'rest_confirm_ledger_entry',
      $ledger . '/(?P<eid>[a-zA-Z0-9_-]+)/reverse'    => 'rest_reverse_ledger_entry',
    );
    foreach ( $routes as $path => $callback ) {
      register_rest_route( self::REST_NAMESPACE, $path, array(
        'methods'             => 'POST',
        'callback'            => array( $this, $callback ),
        'permission_callback' => array( $this, 'require_logged_in' ),
      ) );
    }
  }

  public function require_logged_in(): bool {
    return is_user_logged_in();
  }

  /**
   * Change the ledger in one transaction, for someone who keeps it: a lead or client, or anyone
   * bound by the Pact.
   *
   * @param callable $work Gets the locked row, the user id and their role.
   */
  private static function change( WP_REST_Request $request, callable $work ) {
    $sprint_id = (string) $request->get_param( 'id' );
    $user_id   = get_current_user_id();
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, Xophz_Compass_Xp_Sprints_Access::ROLES );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $result = Xophz_Compass_Xp_Pacts_Chronicle::transact( $sprint_id, function ( array $row ) use ( $access, $user_id, $work ) {
      $keeps_it = in_array( $access['role'], Xophz_Compass_Xp_Sprints_Access::LEDGER_ROLES, true ) || Xophz_Compass_Xp_Sprints_Access::is_party( $row, $user_id );
      return $keeps_it
        ? $work( $row, $user_id, $access['role'] )
        : new WP_Error( 'forbidden', 'Your role on this Sprint cannot do that.', array( 'status' => 403 ) );
    } );
    return is_wp_error( $result )
      ? $result
      : rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $sprint_id ), $user_id ) );
  }

  private static function insert_entry( array $row, int $user_id, array $values ): array {
    global $wpdb;
    $t     = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $entry = $values + array(
      'id'           => Xophz_Compass_Xp_Sprints_Store::uuid(),
      'sprint_id'    => (string) $row['id'],
      'created_by'   => $user_id,
      'confirmation' => Xophz_Compass_Xp_Sprints_Access::other_ledger_viewer_exists( $row, $user_id ) ? 'awaiting' : 'one_sided',
      'created_at'   => current_time( 'mysql' ),
    );
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->insert( $t['sprint_ledger'], $entry ) );
    return $entry;
  }

  private static function find_entry( array $row, string $entry_id ) {
    global $wpdb;
    $t     = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $entry = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['sprint_ledger']} WHERE id = %s AND sprint_id = %s", $entry_id, $row['id'] ), ARRAY_A );
    return $entry ?: new WP_Error( 'entry_not_found', 'Ledger entry not found.', array( 'status' => 404 ) );
  }

  public function rest_add_ledger_entry( WP_REST_Request $request ) {
    $params      = $request->get_json_params() ?: $request->get_params();
    $description = sanitize_text_field( (string) ( $params['description'] ?? '' ) );
    $entry_type  = Xophz_Compass_Xp_Sprints_Store::sanitize_ledger_type( (string) ( $params['entry_type'] ?? 'expense' ) );

    return self::change( $request, function ( array $row, int $user_id, string $role ) use ( $params, $description, $entry_type ) {
      if ( '' === $description ) {
        return new WP_Error( 'missing_description', 'Ledger entry description is required.', array( 'status' => 400 ) );
      }
      if ( 'client_guest' === $role && 'client_payment' !== $entry_type ) {
        return new WP_Error( 'entry_type_forbidden', 'Clients can only add payments.', array( 'status' => 403 ) );
      }
      $entry = self::insert_entry( $row, $user_id, array(
        'entry_type'         => $entry_type,
        'description'        => $description,
        'amount_cents'       => max( 0, (int) ( $params['amount_cents'] ?? 0 ) ),
        'billable_to_client' => ! empty( $params['billable_to_client'] ) ? 1 : 0,
        'status'             => Xophz_Compass_Xp_Sprints_Store::sanitize_ledger_status( (string) ( $params['status'] ?? 'paid' ) ),
      ) );
      return Xophz_Compass_Xp_Pacts_Chronicle::append( (string) $row['id'], $user_id, 'ledger_added', array( 'entry' => $entry['id'], 'entry_type' => $entry_type, 'amount_cents' => $entry['amount_cents'] ) );
    } );
  }

  /** Someone other than whoever made the entry agrees it is right, so it starts to count. */
  public function rest_confirm_ledger_entry( WP_REST_Request $request ) {
    return self::change( $request, function ( array $row, int $user_id, string $role ) use ( $request ) {
      $entry = self::find_entry( $row, (string) $request->get_param( 'eid' ) );
      if ( is_wp_error( $entry ) ) {
        return $entry;
      }
      if ( (int) $entry['created_by'] === $user_id ) {
        return new WP_Error( 'own_entry', 'Someone else has to confirm your own entry.', array( 'status' => 403 ) );
      }
      if ( 'awaiting' !== $entry['confirmation'] ) {
        return new WP_Error( 'not_awaiting', 'This entry is not waiting to be confirmed.', array( 'status' => 409 ) );
      }
      if ( ! Xophz_Compass_Xp_Sprints_Access::can_confirm_entry( $entry, $user_id, $role, Xophz_Compass_Xp_Sprints_Access::seat_standing( $row, $user_id ) ) ) {
        return new WP_Error( 'forbidden', 'Only someone with a seat can confirm this.', array( 'status' => 403 ) );
      }

      self::settle( $entry, $user_id );
      $original = '' !== $entry['reverses_id'] ? self::find_entry( $row, $entry['reverses_id'] ) : null;
      if ( is_array( $original ) && 'awaiting' === $original['confirmation'] ) {
        // Both sides agree the entry was a mistake, so it no longer waits. The two cancel out.
        self::settle( $original, (int) $original['created_by'] === $user_id ? (int) $entry['created_by'] : $user_id );
      }
      return Xophz_Compass_Xp_Pacts_Chronicle::append( (string) $row['id'], $user_id, 'ledger_confirmed', array( 'entry' => $entry['id'] ) );
    } );
  }

  private static function settle( array $entry, int $user_id ): void {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->update(
      $t['sprint_ledger'],
      array( 'confirmation' => 'confirmed', 'confirmed_by' => $user_id, 'confirmed_at' => current_time( 'mysql' ) ),
      array( 'id' => $entry['id'] )
    ) );
  }

  /** Put a mistake right with an equal and opposite entry that points to it. */
  public function rest_reverse_ledger_entry( WP_REST_Request $request ) {
    return self::change( $request, function ( array $row, int $user_id ) use ( $request ) {
      global $wpdb;
      $t     = Xophz_Compass_Xp_Sprints_Schema::table_names();
      $entry = self::find_entry( $row, (string) $request->get_param( 'eid' ) );
      if ( is_wp_error( $entry ) ) {
        return $entry;
      }
      if ( '' !== $entry['reverses_id'] ) {
        return new WP_Error( 'is_reversal', 'This entry already reverses another one.', array( 'status' => 409 ) );
      }
      if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t['sprint_ledger']} WHERE sprint_id = %s AND reverses_id = %s", $row['id'], $entry['id'] ) ) ) {
        return new WP_Error( 'already_reversed', 'This entry has already been reversed.', array( 'status' => 409 ) );
      }
      $reversal = self::insert_entry( $row, $user_id, array(
        'entry_type'         => $entry['entry_type'],
        'description'        => mb_substr( 'Reversal: ' . $entry['description'], 0, 255 ),
        'amount_cents'       => - (int) $entry['amount_cents'],
        'billable_to_client' => (int) $entry['billable_to_client'],
        'status'             => $entry['status'],
        'reverses_id'        => $entry['id'],
      ) );
      return Xophz_Compass_Xp_Pacts_Chronicle::append( (string) $row['id'], $user_id, 'ledger_reversed', array( 'entry' => $reversal['id'], 'reverses' => $entry['id'], 'amount_cents' => $reversal['amount_cents'] ) );
    } );
  }
}
