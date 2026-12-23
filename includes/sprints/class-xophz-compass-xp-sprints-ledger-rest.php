<?php

/**
 * REST API endpoint for a Sprint's money ledger under /xp/v1/sprints/{id}/ledger.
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
  }

  public function require_logged_in(): bool {
    return is_user_logged_in();
  }

  public function rest_add_ledger_entry( WP_REST_Request $request ) {
    global $wpdb;
    $t         = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sprint_id = (string) $request->get_param( 'id' );
    $user_id   = get_current_user_id();
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, array( 'lead', 'client_guest' ) );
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

    $wpdb->insert(
      $t['sprint_ledger'],
      array(
        'id'                 => Xophz_Compass_Xp_Sprints_Store::uuid(),
        'sprint_id'          => $sprint_id,
        'entry_type'         => Xophz_Compass_Xp_Sprints_Store::sanitize_ledger_type( (string) ( $params['entry_type'] ?? 'expense' ) ),
        'description'        => $description,
        'amount_cents'       => max( 0, (int) ( $params['amount_cents'] ?? 0 ) ),
        'billable_to_client' => ! empty( $params['billable_to_client'] ) ? 1 : 0,
        'stripe_payment_id'  => ! empty( $params['stripe_payment_id'] ) ? sanitize_text_field( (string) $params['stripe_payment_id'] ) : null,
        'status'             => Xophz_Compass_Xp_Sprints_Store::sanitize_ledger_status( (string) ( $params['status'] ?? 'paid' ) ),
        'created_at'         => current_time( 'mysql' ),
      ),
      array( '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
    );

    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, $user_id ) );
  }
}
