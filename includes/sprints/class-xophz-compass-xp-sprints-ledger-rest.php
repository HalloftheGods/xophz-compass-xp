<?php

/**
 * REST API endpoints for a Sprint's money ledger under /xp/v1/sprints/{id}/ledger. An entry the other
 * side can see waits for them to confirm it before it counts.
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
    $auth = array( $this, 'require_logged_in' );

    register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)/ledger', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_add_ledger_entry' ),
      'permission_callback' => $auth,
    ) );

    register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)/ledger/(?P<eid>[a-zA-Z0-9_-]+)/confirm', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_confirm_ledger_entry' ),
      'permission_callback' => $auth,
    ) );
  }

  public function require_logged_in(): bool {
    return is_user_logged_in();
  }

  public function rest_add_ledger_entry( WP_REST_Request $request ) {
    global $wpdb;
    $t         = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sprint_id = (string) $request->get_param( 'id' );
    $user_id   = get_current_user_id();
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, Xophz_Compass_Xp_Sprints_Access::LEDGER_ROLES );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $row = $access['row'];

    $hydrated = Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, $user_id );
    if ( empty( $hydrated['can_view_ledger'] ) ) {
      return new WP_Error( 'forbidden', 'Ledger access restricted.', array( 'status' => 403 ) );
    }

    $params      = $request->get_json_params() ?: $request->get_params();
    $description = sanitize_text_field( (string) ( $params['description'] ?? '' ) );
    if ( $description === '' ) {
      return new WP_Error( 'missing_description', 'Ledger entry description is required.', array( 'status' => 400 ) );
    }

    $entry_type = Xophz_Compass_Xp_Sprints_Store::sanitize_ledger_type( (string) ( $params['entry_type'] ?? 'expense' ) );
    if ( 'client_guest' === $access['role'] && 'client_payment' !== $entry_type ) {
      return new WP_Error( 'entry_type_forbidden', 'Clients can only add payments.', array( 'status' => 403 ) );
    }
    $has_other_side = Xophz_Compass_Xp_Sprints_Access::other_ledger_viewer_exists( $row, $user_id );

    $wpdb->insert(
      $t['sprint_ledger'],
      array(
        'id'                 => Xophz_Compass_Xp_Sprints_Store::uuid(),
        'sprint_id'          => $sprint_id,
        'entry_type'         => $entry_type,
        'description'        => $description,
        'amount_cents'       => max( 0, (int) ( $params['amount_cents'] ?? 0 ) ),
        'billable_to_client' => ! empty( $params['billable_to_client'] ) ? 1 : 0,
        'status'             => Xophz_Compass_Xp_Sprints_Store::sanitize_ledger_status( (string) ( $params['status'] ?? 'paid' ) ),
        'created_by'         => $user_id,
        'confirmation'       => $has_other_side ? 'awaiting' : 'one_sided',
        'created_at'         => current_time( 'mysql' ),
      ),
      array( '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%s' )
    );

    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, $user_id ) );
  }

  /** Someone other than whoever made the entry agrees it is right, so it starts to count. */
  public function rest_confirm_ledger_entry( WP_REST_Request $request ) {
    global $wpdb;
    $t         = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sprint_id = (string) $request->get_param( 'id' );
    $entry_id  = (string) $request->get_param( 'eid' );
    $user_id   = get_current_user_id();
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, Xophz_Compass_Xp_Sprints_Access::LEDGER_ROLES );
    if ( is_wp_error( $access ) ) {
      return $access;
    }

    $entry = $wpdb->get_row(
      $wpdb->prepare( "SELECT * FROM {$t['sprint_ledger']} WHERE id = %s AND sprint_id = %s", $entry_id, $sprint_id ),
      ARRAY_A
    );
    if ( ! $entry ) {
      return new WP_Error( 'entry_not_found', 'Ledger entry not found.', array( 'status' => 404 ) );
    }
    if ( (int) $entry['created_by'] === $user_id ) {
      return new WP_Error( 'own_entry', 'Someone else has to confirm your own entry.', array( 'status' => 403 ) );
    }

    // The WHERE clause decides, so an entry is only ever confirmed once.
    $confirmed = $wpdb->update(
      $t['sprint_ledger'],
      array( 'confirmation' => 'confirmed', 'confirmed_by' => $user_id, 'confirmed_at' => current_time( 'mysql' ) ),
      array( 'id' => $entry_id, 'confirmation' => 'awaiting' ),
      array( '%s', '%d', '%s' ),
      array( '%s', '%s' )
    );
    if ( 1 !== $confirmed ) {
      return new WP_Error( 'not_awaiting', 'This entry is not waiting to be confirmed.', array( 'status' => 409 ) );
    }

    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $access['row'], $user_id ) );
  }
}
