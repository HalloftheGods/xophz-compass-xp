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

    $quest_actions = array(
      'submit'    => 'rest_submit_quest',
      'accept'    => 'rest_accept_quest',
      'send-back' => 'rest_send_back_quest',
      'verify'    => 'rest_verify_quest',
    );
    foreach ( $quest_actions as $action => $callback ) {
      register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)/quests/(?P<qid>[a-zA-Z0-9_-]+)/' . $action, array(
        'methods'             => 'POST',
        'callback'            => array( $this, $callback ),
        'permission_callback' => $auth,
      ) );
    }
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
    $reward      = Xophz_Compass_Xp_Hog_Rewards::quest_columns( (string) ( $params['size'] ?? '' ) );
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
        'size'                    => $reward['size'],
        'xp_value'                => $reward['xp_value'],
        'ap_cost'                 => $reward['ap_cost'],
        'status'                  => 'open',
        'triggers_payout_percent' => max( 0, min( 100, (int) ( $params['triggers_payout_percent'] ?? 0 ) ) ),
        'due_date'                => ! empty( $params['due_date'] ) ? sanitize_text_field( (string) $params['due_date'] ) : null,
        'sort_order'              => $sort_order,
        'created_at'              => current_time( 'mysql' ),
      ),
      array( '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%d', '%s' )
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

  /** The assignee hands in their work. With nobody else on the roster it is finished, without XP. */
  public function rest_submit_quest( WP_REST_Request $request ) {
    $found = self::find_quest( $request );
    return is_wp_error( $found ) ? $found : self::submit( $found, $request );
  }

  /** Someone else confirms the work is done, which pays the assignee. */
  public function rest_accept_quest( WP_REST_Request $request ) {
    $found = self::find_quest( $request );
    return is_wp_error( $found ) ? $found : self::accept( $found );
  }

  /** Kept for apps that only know "verify": the assignee submits, anyone else accepts. */
  public function rest_verify_quest( WP_REST_Request $request ) {
    $found = self::find_quest( $request );
    if ( is_wp_error( $found ) ) {
      return $found;
    }
    $is_mine_to_do = in_array( (int) $found['quest']['assignee_id'], array( 0, get_current_user_id() ), true );
    return $is_mine_to_do ? self::submit( $found, $request ) : self::accept( $found );
  }

  public function rest_send_back_quest( WP_REST_Request $request ) {
    $found = self::find_quest( $request );
    if ( is_wp_error( $found ) ) {
      return $found;
    }
    $quest = $found['quest'];
    if ( Xophz_Compass_Xp_Sprints_Access::is_own_quest( $quest, get_current_user_id() ) ) {
      return self::own_quest_error();
    }

    $params = $request->get_json_params() ?: $request->get_params();
    $reason = mb_substr( sanitize_textarea_field( (string) ( $params['reason'] ?? '' ) ), 0, 500 );
    if ( $reason === '' ) {
      return new WP_Error( 'missing_reason', 'Say what needs to change before sending this back.', array( 'status' => 400 ) );
    }

    $changes = array( 'status' => 'in_progress', 'sent_back_reason' => $reason, 'submitted_by' => 0, 'submitted_at' => null );
    if ( 'submitted' !== $quest['status'] || ! self::change_quest( $quest, $changes ) ) {
      return self::not_submitted_error();
    }
    return self::sprint_response( $found['row'] );
  }

  /**
   * The Quest in the route, for someone with a role on its Sprint. Strangers get 404.
   *
   * @return array{row: array, role: string, quest: array}|WP_Error
   */
  private static function find_quest( WP_REST_Request $request ) {
    global $wpdb;
    $t         = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sprint_id = (string) $request->get_param( 'id' );
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, Xophz_Compass_Xp_Sprints_Access::ROLES );
    if ( is_wp_error( $access ) ) {
      return $access;
    }

    $quest = $wpdb->get_row(
      $wpdb->prepare( "SELECT * FROM {$t['quests']} WHERE id = %s AND sprint_id = %s", (string) $request->get_param( 'qid' ), $sprint_id ),
      ARRAY_A
    );
    if ( ! $quest ) {
      return new WP_Error( 'quest_not_found', 'Quest not found.', array( 'status' => 404 ) );
    }
    return $access + array( 'quest' => $quest );
  }

  private static function submit( array $found, WP_REST_Request $request ) {
    $quest   = $found['quest'];
    $user_id = get_current_user_id();
    if ( ! Xophz_Compass_Xp_Sprints_Access::works_on_quest( $quest, $user_id, $found['role'] ) ) {
      return new WP_Error( 'forbidden', 'Only the person doing this Quest can submit it.', array( 'status' => 403 ) );
    }

    $params   = $request->get_json_params() ?: $request->get_params();
    $url      = esc_url_raw( (string) ( $params['vault_asset_url'] ?? '' ) );
    $is_alone = ! self::has_others( (string) $quest['sprint_id'], $user_id );
    $now      = current_time( 'mysql' );
    $changes  = array(
      'status'           => $is_alone ? 'verified' : 'submitted',
      'assignee_id'      => $user_id,
      'submitted_by'     => $user_id,
      'submitted_at'     => $now,
      'accepted_by'      => $is_alone ? $user_id : 0,
      'accepted_at'      => $is_alone ? $now : null,
      'sent_back_reason' => '',
      'vault_asset_url'  => $url ?: $quest['vault_asset_url'],
    );

    $can_submit = in_array( $quest['status'], Xophz_Compass_Xp_Sprints_Access::SUBMITTABLE, true );
    if ( ! $can_submit || ! self::change_quest( $quest, $changes ) ) {
      return new WP_Error( 'already_submitted', 'This Quest has already been submitted.', array( 'status' => 409 ) );
    }

    if ( $is_alone ) {
      self::announce_verified( array_merge( $quest, $changes, array( 'xp_paid' => 0 ) ), $found['row'] );
    }
    return self::sprint_response( $found['row'] );
  }

  private static function accept( array $found ) {
    $quest   = $found['quest'];
    $user_id = get_current_user_id();
    if ( Xophz_Compass_Xp_Sprints_Access::is_own_quest( $quest, $user_id ) ) {
      return self::own_quest_error();
    }

    $changes = array( 'status' => 'verified', 'accepted_by' => $user_id, 'accepted_at' => current_time( 'mysql' ) );
    if ( 'submitted' !== $quest['status'] || ! self::change_quest( $quest, $changes ) ) {
      return self::not_submitted_error();
    }

    $reward = Xophz_Compass_Xp_Hog_Rewards::pay_quest( (int) $quest['assignee_id'], (string) $quest['id'], (string) $quest['size'], (string) $quest['title'], $quest );
    self::announce_verified( array_merge( $quest, $changes, array( 'xp_paid' => $reward['paid_xp'] ) ), $found['row'] );
    return self::sprint_response( $found['row'], array( 'reward' => $reward ) );
  }

  /**
   * Save changes only if nobody has moved the Quest on since it was read, so when two people act at
   * once only one of them succeeds.
   */
  private static function change_quest( array $quest, array $changes ): bool {
    global $wpdb;
    $t       = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $as_read = array( 'id' => $quest['id'], 'status' => $quest['status'], 'assignee_id' => $quest['assignee_id'] );
    return 1 === $wpdb->update( $t['quests'], $changes, $as_read );
  }

  /** Whether anyone besides the user is on the Sprint's roster. */
  private static function has_others( string $sprint_id, int $user_id ): bool {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
    return (bool) $wpdb->get_var(
      $wpdb->prepare( "SELECT 1 FROM {$t['sprint_members']} WHERE sprint_id = %s AND user_id <> %d LIMIT 1", $sprint_id, $user_id )
    );
  }

  private static function announce_verified( array $quest, array $sprint_row ): void {
    $user_id = get_current_user_id();
    do_action( 'xophz_hog_quest_verified', $quest, Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $sprint_row, $user_id ), $user_id );
  }

  private static function sprint_response( array $sprint_row, array $extra = array() ): WP_REST_Response {
    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $sprint_row, get_current_user_id() ) + $extra );
  }

  private static function own_quest_error(): WP_Error {
    return new WP_Error( 'own_quest', 'Someone else has to review your own work.', array( 'status' => 403 ) );
  }

  private static function not_submitted_error(): WP_Error {
    return new WP_Error( 'not_submitted', 'This Quest is not waiting for review.', array( 'status' => 409 ) );
  }
}
