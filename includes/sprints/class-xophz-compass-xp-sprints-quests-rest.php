<?php

/**
 * REST API endpoints for a Sprint's Quests under /xp/v1/sprints/{id}/quests.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Sprints_Quests_Rest {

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

    register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)/quests', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_add_quest' ),
      'permission_callback' => $auth,
    ) );

    register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)/quests/(?P<qid>[a-zA-Z0-9_-]+)/verify', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_verify_quest' ),
      'permission_callback' => $auth,
    ) );
  }

  public function require_logged_in(): bool {
    return is_user_logged_in();
  }

  public function rest_add_quest( WP_REST_Request $request ) {
    global $wpdb;
    $t         = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sprint_id = (string) $request->get_param( 'id' );
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, array( 'lead', 'member' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $row = $access['row'];

    $params = $request->get_json_params() ?: $request->get_params();
    $title  = sanitize_text_field( (string) ( $params['title'] ?? '' ) );
    if ( $title === '' ) {
      return new WP_Error( 'missing_title', 'Quest title is required.', array( 'status' => 400 ) );
    }

    $assignee_id = (int) ( $params['assignee_id'] ?? get_current_user_id() );
    if ( $assignee_id > 0 && ! Xophz_Compass_Xp_Sprints_Access::is_member( $sprint_id, $assignee_id ) ) {
      return new WP_Error( 'invalid_assignee', 'A Quest can only be assigned to someone in this Sprint.', array( 'status' => 400 ) );
    }
    $ap_cost     = max( 0, (int) ( $params['ap_cost'] ?? 10 ) );
    $sort_order  = (int) $wpdb->get_var(
      $wpdb->prepare( "SELECT COUNT(*) FROM {$t['quests']} WHERE sprint_id = %s", $sprint_id )
    );

    $wpdb->insert(
      $t['quests'],
      array(
        'id'                      => Xophz_Compass_Xp_Sprints_Store::uuid(),
        'sprint_id'               => $sprint_id,
        'assignee_id'             => $assignee_id,
        'title'                   => $title,
        'xp_value'                => max( 0, (int) ( $params['xp_value'] ?? 100 ) ),
        'ap_cost'                 => $ap_cost,
        'status'                  => 'open',
        'triggers_payout_percent' => max( 0, min( 100, (int) ( $params['triggers_payout_percent'] ?? 0 ) ) ),
        'due_date'                => ! empty( $params['due_date'] ) ? sanitize_text_field( (string) $params['due_date'] ) : null,
        'sort_order'              => $sort_order,
        'created_at'              => current_time( 'mysql' ),
      ),
      array( '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%d', '%s', '%d', '%s' )
    );

    $hydrated    = Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, get_current_user_id() );
    $assignee_ap = $assignee_id > 0 ? Xophz_Compass_Xp_Sprints_Store::get_user_weekly_ap( $assignee_id ) : 0;

    return rest_ensure_response(
      array(
        'sprint'          => $hydrated,
        'ap_warning'      => $assignee_ap > Xophz_Compass_Xp_Sprints_Store::WEEKLY_AP_CAP,
        'assignee_ap_now' => $assignee_ap,
      )
    );
  }

  public function rest_verify_quest( WP_REST_Request $request ) {
    global $wpdb;
    $t         = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sprint_id = (string) $request->get_param( 'id' );
    $quest_id  = (string) $request->get_param( 'qid' );
    $user_id   = get_current_user_id();

    $access = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, array( 'lead', 'member' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $row = $access['row'];

    $quest = $wpdb->get_row(
      $wpdb->prepare( "SELECT * FROM {$t['quests']} WHERE id = %s AND sprint_id = %s", $quest_id, $sprint_id ),
      ARRAY_A
    );
    if ( ! $quest ) {
      return new WP_Error( 'quest_not_found', 'Quest not found.', array( 'status' => 404 ) );
    }
    if ( 'lead' !== $access['role'] && (int) $quest['assignee_id'] !== $user_id ) {
      return new WP_Error( 'forbidden', 'Only the lead or the assignee can verify this Quest.', array( 'status' => 403 ) );
    }

    $params          = $request->get_json_params() ?: $request->get_params();
    $vault_asset_url = esc_url_raw( (string) ( $params['vault_asset_url'] ?? ( $quest['vault_asset_url'] ?? '' ) ) );
    $was_verified    = ( (string) $quest['status'] ) === 'verified';

    $wpdb->update(
      $t['quests'],
      array(
        'status'          => 'verified',
        'vault_asset_url' => $vault_asset_url ?: null,
      ),
      array( 'id' => $quest_id ),
      array( '%s', '%s' ),
      array( '%s' )
    );

    if ( ! $was_verified && class_exists( 'Xophz_Compass_Xp_Ledger' ) ) {
      $awardee = (int) ( $quest['assignee_id'] ?: $user_id );
      Xophz_Compass_Xp_Ledger::record(
        array(
          'user_id'         => $awardee,
          'xp_delta'        => (int) $quest['xp_value'],
          'ap_delta'        => (int) $quest['ap_cost'],
          'source_type'     => 'hog_sprint_quest',
          'source_id'       => $quest_id,
          'idempotency_key' => 'hog_quest_verify_' . $quest_id,
          'reason'          => 'Verified Quest: ' . $quest['title'],
        )
      );
    }

    $hydrated = Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, $user_id );
    if ( ! $was_verified ) {
      $quest['status']          = 'verified';
      $quest['vault_asset_url'] = $vault_asset_url;
      do_action( 'xophz_hog_quest_verified', $quest, $hydrated, $user_id );
    }

    return rest_ensure_response( $hydrated );
  }
}
