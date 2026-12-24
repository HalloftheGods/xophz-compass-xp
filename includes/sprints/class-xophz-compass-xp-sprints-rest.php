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
      'permission_callback' => array( $this, 'require_admin' ),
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

    register_rest_route( self::REST_NAMESPACE, '/sprints/(?P<id>[a-zA-Z0-9_-]+)/checkin', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_add_checkin' ),
      'permission_callback' => $auth,
    ) );
  }

  public function require_logged_in(): bool {
    return is_user_logged_in();
  }

  /** The CRM list holds customers' contact details. */
  public function require_admin(): bool {
    return current_user_can( 'manage_options' );
  }

  /**
   * A Sprint or blueprint can only be created in a Realm its creator owns. A missing Realm gets the
   * same answer, so the reply never says whether one exists.
   *
   * @return true|WP_Error
   */
  public static function require_owned_realm( string $realm_id, int $user_id ) {
    $realm = Xophz_Compass_Xp_Sprints_Store::get_realm( $realm_id );
    if ( $realm && (int) $realm['owner_id'] === $user_id ) {
      return true;
    }
    return new WP_Error( 'realm_forbidden', 'You can only create in a Realm you own.', array( 'status' => 403 ) );
  }

  /** Whether every Quest sent with a new Sprint is for its creator, or for nobody yet (0). */
  private static function are_assignable_to( array $quests, int $creator_id ): bool {
    foreach ( $quests as $quest ) {
      if ( ! in_array( (int) ( $quest['assignee_id'] ?? $creator_id ), array( 0, $creator_id ), true ) ) {
        return false;
      }
    }
    return true;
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
    $owned = self::require_owned_realm( $realm_id, $user_id );
    if ( is_wp_error( $owned ) ) {
      return $owned;
    }

    $sent_quests = is_array( $params['quests'] ?? null ) ? $params['quests'] : null;
    if ( $sent_quests && ! self::are_assignable_to( $sent_quests, $user_id ) ) {
      return new WP_Error( 'invalid_assignee', 'Quests sent with a new Sprint can only be assigned to you.', array( 'status' => 400 ) );
    }

    $draft = isset( $params['kit'] ) ? self::draft_terms( $params ) : null;
    if ( is_wp_error( $draft ) ) {
      return $draft;
    }
    if ( $draft ) {
      $sent_quests = array();
    }

    $blueprint    = Xophz_Compass_Xp_Sprints_Store::get_blueprint_for( (string) ( $params['blueprint_id'] ?? '' ), $user_id );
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

    $sprint  = array(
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
    );
    if ( $draft ) {
      $sprint = array_merge( $sprint, array( 'status' => 'draft', 'title' => sanitize_text_field( $draft['title'] ), 'target_date' => null, 'billing_type' => 'none', 'budget_cents' => 0 ) );
    }
    $seat_id = ! $draft || false === ( $params['take_seat'] ?? true ) ? '' : (string) ( $params['seat_id'] ?? $draft['seats'][0]['id'] );
    $created = Xophz_Compass_Xp_Pacts_Chronicle::transact(
      $sprint_id,
      function () use ( $sprint_id, $user_id, $draft, $seat_id ) {
        self::insert_lead( $sprint_id, $user_id );
        Xophz_Compass_Xp_Pacts_Chronicle::append( $sprint_id, $user_id, 'created', array() );
        return $draft ? Xophz_Compass_Xp_Pacts_Rest::start( $sprint_id, $user_id, $draft, $seat_id ) : true;
      },
      function () use ( $sprint, $t, $wpdb ) {
        Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->insert( $t['sprints'], $sprint ) );
      }
    );
    if ( is_wp_error( $created ) ) {
      return $created;
    }
    $is_saved = true;

    $seed_quests  = $sent_quests ?? ( $blueprint['template']['quests'] ?? array() );
    $quest_titles = array();

    foreach ( $seed_quests as $index => $q ) {
      if ( empty( $q['title'] ) ) {
        continue;
      }
      $size   = null === $sent_quests ? Xophz_Compass_Xp_Hog_Rewards::template_size( $q ) : (string) ( $q['size'] ?? '' );
      $reward = Xophz_Compass_Xp_Hog_Rewards::quest_columns( $size );

      $quest_title    = sanitize_text_field( (string) $q['title'] );
      $quest_titles[] = $quest_title;
      $is_quest_saved = false !== $wpdb->insert(
        $t['quests'],
        array(
          'id'                      => Xophz_Compass_Xp_Sprints_Store::uuid(),
          'sprint_id'               => $sprint_id,
          'assignee_id'             => null === $sent_quests ? $user_id : (int) ( $q['assignee_id'] ?? $user_id ),
          'title'                   => $quest_title,
          'size'                    => $reward['size'],
          'xp_value'                => $reward['xp_value'],
          'ap_cost'                 => $reward['ap_cost'],
          'status'                  => 'open',
          'triggers_payout_percent' => max( 0, min( 100, (int) ( $q['triggers_payout_percent'] ?? 0 ) ) ),
          'due_date'                => ! empty( $q['due_date'] ) ? sanitize_text_field( (string) $q['due_date'] ) : null,
          'sort_order'              => (int) $index,
          'created_at'              => current_time( 'mysql' ),
        ),
        array( '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%d', '%s' )
      );
      $is_saved       = $is_saved && $is_quest_saved;
    }

    // Only once the Sprint holds every Quest, so a failed save loses no milestone.
    if ( $party_id > 0 && $is_saved ) {
      Xophz_Compass_Xp_Party_Sprint_Link::drop_duplicate_milestones( $party_id, $quest_titles );
    }

    $row      = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $sprint_id );
    $hydrated = Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, $user_id );
    do_action( 'xophz_hog_sprint_created', $hydrated, $user_id );

    return rest_ensure_response( $hydrated );
  }

  /** The first draft for a new Pact: its kit, with anything the request already filled in. */
  private static function draft_terms( array $params ) {
    $kit = Xophz_Compass_Xp_Pacts_Kits::get( is_string( $params['kit'] ) ? $params['kit'] : '' );
    if ( ! $kit ) {
      return new WP_Error( 'unknown_kit', 'That kind of Pact does not exist.', array( 'status' => 400 ) );
    }
    $sent = is_array( $params['terms'] ?? null ) ? $params['terms'] : array();
    return Xophz_Compass_Xp_Pacts_Terms::normalise(
      array( 'kit' => $kit['id'] ) + $sent + array( 'title' => $params['title'] ?? '' ) + $kit['terms'],
      false
    );
  }

  private static function insert_lead( string $sprint_id, int $user_id ): void {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->insert(
      $t['sprint_members'],
      array( 'sprint_id' => $sprint_id, 'user_id' => $user_id, 'role' => 'lead', 'payout_split_percent' => 0, 'joined_at' => current_time( 'mysql' ) )
    ) );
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

    // Checked on the locked row, so an edit cannot slip in while the terms take effect.
    $saved = Xophz_Compass_Xp_Pacts_Chronicle::transact( $sprint_id, function ( array $row ) use ( $wpdb, $t, $params, $data, $formats ) {
      $refusal = self::agreed_fields_error( $row, $params );
      if ( $refusal || empty( $data ) ) {
        return $refusal ?? true;
      }
      return Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->update( $t['sprints'], $data, array( 'id' => $row['id'] ), $formats, array( '%s' ) ) );
    }, null, true );
    if ( is_wp_error( $saved ) ) {
      return $saved;
    }

    $fresh = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $sprint_id );
    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $fresh, get_current_user_id() ) );
  }

  /** What a Pact agrees to changes only through its terms. A finished one can still be put away. */
  private static function agreed_fields_error( array $row, array $params ): ?WP_Error {
    $is_touched = array_intersect_key( $params, array_flip( array( 'title', 'status', 'target_date', 'billing_type', 'budget_cents' ) ) );
    if ( Xophz_Compass_Xp_Pacts_Chronicle::is_finished( $row ) ) {
      return array( 'status' => 'archived' ) === $is_touched ? null : Xophz_Compass_Xp_Pacts_Chronicle::finished_error();
    }
    $is_governed = '' !== (string) $row['kit'] && ( (int) $row['sealed_version'] > 0 || in_array( $row['status'], array( 'draft', 'offered' ), true ) );
    return $is_governed && $is_touched
      ? new WP_Error( 'pact_sealed', 'This is part of the terms. Change it there, so everyone can agree to it.', array( 'status' => 409 ) )
      : null;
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
      $template_quests[] = array_merge(
        array( 'title' => $q['title'], 'triggers_payout_percent' => $q['triggers_payout_percent'] ),
        Xophz_Compass_Xp_Hog_Rewards::quest_columns( Xophz_Compass_Xp_Hog_Rewards::template_size( $q ) )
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

  /** One date with no record of what was agreed. Sealing the terms replaced it. */
  public function rest_sign_sprint( WP_REST_Request $request ) {
    $access = Xophz_Compass_Xp_Sprints_Access::require_role( (string) $request->get_param( 'id' ) );
    return is_wp_error( $access )
      ? $access
      : new WP_Error( 'sign_replaced', 'Signing is now done by sealing written terms.', array( 'status' => 410 ) );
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

    $joined = Xophz_Compass_Xp_Sprints_Invites::join( $row, $user_id, 'member' );
    if ( is_wp_error( $joined ) ) {
      return $joined;
    }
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

    $member = array(
      'sprint_id'            => $sprint_id,
      'user_id'              => $user_id,
      'role'                 => Xophz_Compass_Xp_Sprints_Store::sanitize_member_role( (string) ( $params['role'] ?? 'member' ) ),
      'payout_split_percent' => max( 0, min( 100, (int) ( $params['payout_split_percent'] ?? 0 ) ) ),
      'joined_at'            => current_time( 'mysql' ),
    );
    $added  = Xophz_Compass_Xp_Pacts_Chronicle::transact( $sprint_id, function () use ( $wpdb, $t, $member ) {
      $is_new = ! Xophz_Compass_Xp_Sprints_Access::is_member( $member['sprint_id'], $member['user_id'] );
      Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->replace( $t['sprint_members'], $member ) );
      return $is_new
        ? Xophz_Compass_Xp_Pacts_Chronicle::append( $member['sprint_id'], get_current_user_id(), 'joined', array( 'user_id' => $member['user_id'], 'role' => $member['role'] ) )
        : true;
    } );
    if ( is_wp_error( $added ) ) {
      return $added;
    }

    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, get_current_user_id() ) );
  }

  public function rest_add_checkin( WP_REST_Request $request ) {
    global $wpdb;
    $t         = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $sprint_id = (string) $request->get_param( 'id' );
    $user_id   = get_current_user_id();
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, Xophz_Compass_Xp_Sprints_Access::ROLES );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $row = $access['row'];

    $params = $request->get_json_params() ?: $request->get_params();
    $note   = sanitize_textarea_field( (string) ( $params['note'] ?? '' ) );
    if ( $note === '' ) {
      return new WP_Error( 'missing_note', 'Check-in update cannot be empty.', array( 'status' => 400 ) );
    }

    // Every note is kept; only the first in this Sprint each site day pays.
    $checkin_id = Xophz_Compass_Xp_Sprints_Store::uuid();
    $daily_key  = 'hog_checkin_' . $sprint_id . '_' . $user_id . '_' . current_time( 'Y-m-d' );
    $checkin    = array( 'id' => $checkin_id, 'sprint_id' => $sprint_id, 'user_id' => $user_id, 'note' => $note, 'xp_awarded' => 0, 'created_at' => current_time( 'mysql' ) );
    $saved      = Xophz_Compass_Xp_Pacts_Chronicle::transact( $sprint_id, function () use ( $wpdb, $t, $checkin ) {
      Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->insert( $t['sprint_checkins'], $checkin ) );
      return Xophz_Compass_Xp_Pacts_Chronicle::append( $checkin['sprint_id'], $checkin['user_id'], 'checkin', array( 'checkin_id' => $checkin['id'] ) );
    } );
    if ( is_wp_error( $saved ) ) {
      return $saved;
    }
    $paid = Xophz_Compass_Xp_Hog_Rewards::pay( $user_id, 10, 0, 0, 'hog_sprint_checkin', $checkin_id, $daily_key, 'Fireside Check-in: ' . $row['title'] );
    $wpdb->update( $t['sprint_checkins'], array( 'xp_awarded' => $paid['paid_xp'] ), array( 'id' => $checkin_id ) );

    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, $user_id ) );
  }
}
