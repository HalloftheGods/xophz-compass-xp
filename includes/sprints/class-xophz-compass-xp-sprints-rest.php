<?php

/**
 * REST API endpoints for Hall of the Gods (HOG) Sprints under /xp/v1.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Sprints_Rest {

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

    register_rest_route( self::REST_NAMESPACE, '/realms', array(
      array(
        'methods'             => 'GET',
        'callback'            => array( $this, 'rest_list_realms' ),
        'permission_callback' => $auth,
      ),
      array(
        'methods'             => 'POST',
        'callback'            => array( $this, 'rest_create_realm' ),
        'permission_callback' => $auth,
      ),
    ) );

    register_rest_route( self::REST_NAMESPACE, '/realms/(?P<id>[a-zA-Z0-9_-]+)', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_update_realm' ),
      'permission_callback' => $auth,
    ) );

    register_rest_route( self::REST_NAMESPACE, '/sprint-blueprints', array(
      array(
        'methods'             => 'GET',
        'callback'            => array( $this, 'rest_list_blueprints' ),
        'permission_callback' => $auth,
      ),
      array(
        'methods'             => 'POST',
        'callback'            => array( $this, 'rest_create_blueprint' ),
        'permission_callback' => $auth,
      ),
    ) );

    register_rest_route( self::REST_NAMESPACE, '/sprints', array(
      array(
        'methods'             => 'GET',
        'callback'            => array( $this, 'rest_list_sprints' ),
        'permission_callback' => $auth,
      ),
      array(
        'methods'             => 'POST',
        'callback'            => array( $this, 'rest_create_sprint' ),
        'permission_callback' => $auth,
      ),
    ) );

    register_rest_route( self::REST_NAMESPACE, '/sprints/crm-context', array(
      'methods'             => 'GET',
      'callback'            => array( $this, 'rest_crm_context' ),
      'permission_callback' => $auth,
    ) );

    register_rest_route( self::REST_NAMESPACE, '/sprints/summon/(?P<code>[a-zA-Z0-9_-]+)', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_summon_by_code' ),
      'permission_callback' => $auth,
    ) );

    register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)', array(
      array(
        'methods'             => 'GET',
        'callback'            => array( $this, 'rest_get_sprint' ),
        'permission_callback' => $auth,
      ),
      array(
        'methods'             => 'POST',
        'callback'            => array( $this, 'rest_update_sprint' ),
        'permission_callback' => $auth,
      ),
    ) );

    register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)/save-blueprint', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_save_blueprint' ),
      'permission_callback' => $auth,
    ) );

    register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)/sign', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_sign_sprint' ),
      'permission_callback' => $auth,
    ) );

    register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)/members', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_add_member' ),
      'permission_callback' => $auth,
    ) );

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

    register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)/ledger', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_add_ledger_entry' ),
      'permission_callback' => $auth,
    ) );

    register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)/checkin', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_add_checkin' ),
      'permission_callback' => $auth,
    ) );
  }

  public function require_logged_in(): bool {
    return is_user_logged_in();
  }

  public function rest_list_realms() {
    $realms = Xophz_Compass_Xp_Sprints_Store::list_realms( get_current_user_id() );
    return rest_ensure_response( array( 'realms' => $realms ) );
  }

  public function rest_create_realm( WP_REST_Request $request ) {
    $params             = $request->get_json_params() ?: $request->get_params();
    $params['owner_id'] = get_current_user_id();
    $realm              = Xophz_Compass_Xp_Sprints_Store::create_realm( $params );
    return rest_ensure_response( $realm );
  }

  public function rest_update_realm( WP_REST_Request $request ) {
    $realm_id = (string) $request->get_param( 'id' );
    $realm    = Xophz_Compass_Xp_Sprints_Store::get_realm( $realm_id );
    if ( ! $realm ) {
      return new WP_Error( 'not_found', 'Realm not found.', array( 'status' => 404 ) );
    }
    $user_id = get_current_user_id();
    if ( (int) $realm['owner_id'] !== $user_id && ! current_user_can( 'manage_options' ) ) {
      return new WP_Error( 'forbidden', 'Only the Realm owner can update settings.', array( 'status' => 403 ) );
    }
    $params  = $request->get_json_params() ?: $request->get_params();
    $updated = Xophz_Compass_Xp_Sprints_Store::update_realm( $realm_id, $params );
    return rest_ensure_response( $updated );
  }

  public function rest_list_blueprints( WP_REST_Request $request ) {
    $realm_id   = $request->get_param( 'realm_id' );
    $blueprints = Xophz_Compass_Xp_Sprints_Store::list_blueprints( $realm_id ? (string) $realm_id : null );
    return rest_ensure_response( array( 'blueprints' => $blueprints ) );
  }

  public function rest_create_blueprint( WP_REST_Request $request ) {
    $params = $request->get_json_params() ?: $request->get_params();
    if ( empty( $params['realm_id'] ) ) {
      $realm              = Xophz_Compass_Xp_Sprints_Store::ensure_personal_realm( get_current_user_id() );
      $params['realm_id'] = $realm['id'];
    }
    $bp = Xophz_Compass_Xp_Sprints_Store::create_blueprint( $params );
    return rest_ensure_response( $bp );
  }

  public function rest_crm_context() {
    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Questsbook_Bridge::list_crm_context() );
  }

  public function rest_list_sprints( WP_REST_Request $request ) {
    $user_id  = get_current_user_id();
    $realm_id = $request->get_param( 'realm_id' );
    $sprints  = Xophz_Compass_Xp_Sprints_Store::list_sprints_for_user( $user_id, $realm_id ? (string) $realm_id : null );
    return rest_ensure_response( array( 'sprints' => $sprints ) );
  }

  public function rest_get_sprint( WP_REST_Request $request ) {
    $access = Xophz_Compass_Xp_Sprints_Access::require_role( (string) $request->get_param( 'id' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $access['row'], get_current_user_id() ) );
  }

  /** A published party post whose leader (post author) is the user. */
  private static function user_leads_party( int $party_id, int $user_id ): bool {
    $post = get_post( $party_id );
    return $post
      && Xophz_Compass_Xp_Parties::CPT === $post->post_type
      && 'publish' === $post->post_status
      && (int) $post->post_author === $user_id;
  }

  public function rest_create_sprint( WP_REST_Request $request ) {
    global $wpdb;
    $t       = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $user_id = get_current_user_id();
    $params  = $request->get_json_params() ?: $request->get_params();

    $realm_id = ! empty( $params['realm_id'] ) ? (string) $params['realm_id'] : '';
    if ( $realm_id === '' ) {
      $realm    = Xophz_Compass_Xp_Sprints_Store::ensure_personal_realm( $user_id );
      $realm_id = $realm['id'];
    }

    $blueprint    = ! empty( $params['blueprint_id'] )
      ? Xophz_Compass_Xp_Sprints_Store::get_blueprint( (string) $params['blueprint_id'] )
      : null;
    $duration     = $blueprint ? (int) $blueprint['default_duration_days'] : 30;
    $default_date = gmdate( 'Y-m-d', strtotime( "+{$duration} days" ) );

    $sprint_id   = Xophz_Compass_Xp_Sprints_Store::uuid();
    $title       = sanitize_text_field( (string) ( $params['title'] ?? ( $blueprint['title'] ?? 'Untitled Sprint' ) ) );
    $target_date = ! empty( $params['target_date'] ) ? sanitize_text_field( (string) $params['target_date'] ) : $default_date;
    $billing     = Xophz_Compass_Xp_Sprints_Store::sanitize_billing_type( (string) ( $params['billing_type'] ?? 'none' ) );
    $budget      = isset( $params['budget_cents'] )
      ? max( 0, (int) $params['budget_cents'] )
      : ( $blueprint ? (int) $blueprint['suggested_price_cents'] : 0 );

    $party_id = max( 0, (int) ( $params['party_id'] ?? 0 ) );
    if ( $party_id > 0 && ! self::user_leads_party( $party_id, $user_id ) ) {
      return new WP_Error( 'xp_forge_party_forbidden', 'You can only link a sprint to a party you lead.', array( 'status' => 403 ) );
    }

    $wpdb->insert(
      $t['sprints'],
      array(
        'id'              => $sprint_id,
        'realm_id'        => $realm_id,
        'blueprint_id'    => $blueprint ? $blueprint['id'] : null,
        'title'           => $title,
        'status'          => 'active',
        'target_date'     => $target_date,
        'checkin_cadence' => sanitize_text_field( (string) ( $params['checkin_cadence'] ?? 'Daily' ) ),
        'billing_type'    => $billing,
        'budget_cents'    => $budget,
        'deposit_percent' => max( 0, min( 100, (int) ( $params['deposit_percent'] ?? 50 ) ) ),
        'invite_code'     => Xophz_Compass_Xp_Sprints_Store::generate_invite_code(),
        'qb_deal_id'      => max( 0, (int) ( $params['qb_deal_id'] ?? 0 ) ),
        'qb_contact_id'   => max( 0, (int) ( $params['qb_contact_id'] ?? 0 ) ),
        'party_id'        => $party_id,
        'created_at'      => current_time( 'mysql' ),
      ),
      array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%d', '%s' )
    );

    $wpdb->insert(
      $t['sprint_members'],
      array(
        'sprint_id'            => $sprint_id,
        'user_id'              => $user_id,
        'role'                 => 'lead',
        'payout_split_percent' => 0,
        'joined_at'            => current_time( 'mysql' ),
      ),
      array( '%s', '%d', '%s', '%d', '%s' )
    );

    $seed_quests = is_array( $params['quests'] ?? null )
      ? $params['quests']
      : ( $blueprint['template']['quests'] ?? array() );

    foreach ( $seed_quests as $index => $q ) {
      if ( empty( $q['title'] ) ) {
        continue;
      }
      $wpdb->insert(
        $t['quests'],
        array(
          'id'                      => Xophz_Compass_Xp_Sprints_Store::uuid(),
          'sprint_id'               => $sprint_id,
          'assignee_id'             => (int) ( $q['assignee_id'] ?? $user_id ),
          'title'                   => sanitize_text_field( (string) $q['title'] ),
          'xp_value'                => max( 0, (int) ( $q['xp_value'] ?? 100 ) ),
          'ap_cost'                 => max( 0, (int) ( $q['ap_cost'] ?? 10 ) ),
          'status'                  => 'open',
          'triggers_payout_percent' => max( 0, min( 100, (int) ( $q['triggers_payout_percent'] ?? 0 ) ) ),
          'due_date'                => ! empty( $q['due_date'] ) ? sanitize_text_field( (string) $q['due_date'] ) : null,
          'sort_order'              => (int) $index,
          'created_at'              => current_time( 'mysql' ),
        ),
        array( '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%d', '%s', '%d', '%s' )
      );
    }

    $row      = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $sprint_id );
    $hydrated = Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, $user_id );
    do_action( 'xophz_hog_sprint_created', $hydrated, $user_id );

    return rest_ensure_response( $hydrated );
  }

  public function rest_update_sprint( WP_REST_Request $request ) {
    global $wpdb;
    $t         = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sprint_id = (string) $request->get_param( 'id' );
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, array( 'lead' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }

    $params  = $request->get_json_params() ?: $request->get_params();
    $data    = array();
    $formats = array();

    if ( isset( $params['title'] ) ) {
      $data['title'] = sanitize_text_field( (string) $params['title'] );
      $formats[]     = '%s';
    }
    if ( isset( $params['status'] ) ) {
      $data['status'] = Xophz_Compass_Xp_Sprints_Store::sanitize_sprint_status( (string) $params['status'] );
      $formats[]      = '%s';
    }
    if ( isset( $params['target_date'] ) ) {
      $data['target_date'] = sanitize_text_field( (string) $params['target_date'] );
      $formats[]           = '%s';
    }
    if ( isset( $params['billing_type'] ) ) {
      $data['billing_type'] = Xophz_Compass_Xp_Sprints_Store::sanitize_billing_type( (string) $params['billing_type'] );
      $formats[]            = '%s';
    }
    if ( isset( $params['budget_cents'] ) ) {
      $data['budget_cents'] = max( 0, (int) $params['budget_cents'] );
      $formats[]            = '%d';
    }

    if ( ! empty( $data ) ) {
      $wpdb->update( $t['sprints'], $data, array( 'id' => $sprint_id ), $formats, array( '%s' ) );
    }

    $fresh = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $sprint_id );
    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $fresh, get_current_user_id() ) );
  }

  public function rest_save_blueprint( WP_REST_Request $request ) {
    $sprint_id = (string) $request->get_param( 'id' );
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, array( 'lead' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $row = $access['row'];

    $hydrated = Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, get_current_user_id() );
    $params   = $request->get_json_params() ?: $request->get_params();

    $template_quests = array();
    foreach ( $hydrated['quests'] as $q ) {
      $template_quests[] = array(
        'title'                   => $q['title'],
        'xp_value'                => $q['xp_value'],
        'ap_cost'                 => $q['ap_cost'],
        'triggers_payout_percent' => $q['triggers_payout_percent'],
      );
    }

    $blueprint = Xophz_Compass_Xp_Sprints_Store::create_blueprint(
      array(
        'realm_id'              => $hydrated['realm_id'],
        'title'                 => (string) ( $params['title'] ?? ( $hydrated['title'] . ' SOP' ) ),
        'description'           => (string) ( $params['description'] ?? 'Saved from Sprint ' . $hydrated['title'] ),
        'default_duration_days' => max( 1, (int) ( $params['default_duration_days'] ?? 30 ) ),
        'suggested_price_cents' => (int) $row['budget_cents'],
        'template'              => array(
          'checkin_cadence' => $hydrated['checkin_cadence'],
          'quests'          => $template_quests,
        ),
      )
    );

    return rest_ensure_response( $blueprint );
  }

  public function rest_sign_sprint( WP_REST_Request $request ) {
    global $wpdb;
    $t         = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sprint_id = (string) $request->get_param( 'id' );
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, array( 'lead', 'client_guest' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }

    $now = current_time( 'mysql' );
    $wpdb->update(
      $t['sprints'],
      array( 'client_signed_at' => $now ),
      array( 'id' => $sprint_id ),
      array( '%s' ),
      array( '%s' )
    );

    $fresh    = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $sprint_id );
    $hydrated = Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $fresh, get_current_user_id() );
    do_action( 'xophz_hog_sprint_signed', $hydrated, get_current_user_id() );

    return rest_ensure_response( $hydrated );
  }

  /**
   * Join a Sprint from a summon link. The code is either a role-scoped invite token (see
   * Xophz_Compass_Xp_Sprints_Invites) or a Sprint's legacy invite_code, which only ever grants
   * member. The role always comes from the server, never from the request.
   */
  public function rest_summon_by_code( WP_REST_Request $request ) {
    $code    = (string) $request->get_param( 'code' );
    $user_id = get_current_user_id();

    if ( Xophz_Compass_Xp_Sprints_Invites::get_invite( $code ) ) {
      return Xophz_Compass_Xp_Sprints_Invites::redeem( $code, $user_id );
    }

    $row = Xophz_Compass_Xp_Sprints_Store::get_sprint_by_invite_code( $code );
    if ( ! $row ) {
      return new WP_Error( 'invalid_code', 'Summon link code not found.', array( 'status' => 404 ) );
    }

    Xophz_Compass_Xp_Sprints_Invites::join( $row, $user_id, 'member' );
    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, $user_id ) );
  }

  public function rest_add_member( WP_REST_Request $request ) {
    global $wpdb;
    $t         = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sprint_id = (string) $request->get_param( 'id' );
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, array( 'lead' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $row = $access['row'];

    $params  = $request->get_json_params() ?: $request->get_params();
    $user_id = (int) ( $params['user_id'] ?? 0 );
    if ( $user_id <= 0 ) {
      return new WP_Error( 'invalid_user', 'A valid user_id is required.', array( 'status' => 400 ) );
    }

    $wpdb->replace(
      $t['sprint_members'],
      array(
        'sprint_id'            => $sprint_id,
        'user_id'              => $user_id,
        'role'                 => Xophz_Compass_Xp_Sprints_Store::sanitize_member_role( (string) ( $params['role'] ?? 'member' ) ),
        'payout_split_percent' => max( 0, min( 100, (int) ( $params['payout_split_percent'] ?? 0 ) ) ),
        'joined_at'            => current_time( 'mysql' ),
      ),
      array( '%s', '%d', '%s', '%d', '%s' )
    );

    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, get_current_user_id() ) );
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

  public function rest_add_checkin( WP_REST_Request $request ) {
    global $wpdb;
    $t         = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sprint_id = (string) $request->get_param( 'id' );
    $user_id   = get_current_user_id();
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $row = $access['row'];

    $params = $request->get_json_params() ?: $request->get_params();
    $note   = sanitize_textarea_field( (string) ( $params['note'] ?? '' ) );
    if ( $note === '' ) {
      return new WP_Error( 'missing_note', 'Check-in update cannot be empty.', array( 'status' => 400 ) );
    }

    $checkin_id = Xophz_Compass_Xp_Sprints_Store::uuid();
    $wpdb->insert(
      $t['sprint_checkins'],
      array(
        'id'         => $checkin_id,
        'sprint_id'  => $sprint_id,
        'user_id'    => $user_id,
        'note'       => $note,
        'xp_awarded' => 10,
        'created_at' => current_time( 'mysql' ),
      ),
      array( '%s', '%s', '%d', '%s', '%d', '%s' )
    );

    if ( class_exists( 'Xophz_Compass_Xp_Ledger' ) ) {
      Xophz_Compass_Xp_Ledger::record(
        array(
          'user_id'         => $user_id,
          'xp_delta'        => 10,
          'ap_delta'        => 0,
          'source_type'     => 'hog_sprint_checkin',
          'source_id'       => $checkin_id,
          'idempotency_key' => 'hog_checkin_' . $checkin_id,
          'reason'          => 'Fireside Check-in: ' . $row['title'],
        )
      );
    }

    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, $user_id ) );
  }
}
