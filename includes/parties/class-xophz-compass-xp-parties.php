<?php
/**
 * Hall of the Gods Parties & Projects API.
 *
 * Collaborative quests with roles, XP-bounty milestones, and accountability check-ins.
 */
class Xophz_Compass_Xp_Parties {
  private $plugin_name;
  private $version;

  const CPT             = 'hall_party';
  const META_REALM      = '_hall_party_realm';
  const META_ROLES      = '_hall_party_roles';
  const META_MEMBERS    = '_hall_party_members';
  const META_MILESTONES = '_hall_party_milestones';
  const META_CHECKINS   = '_hall_party_checkins';
  const META_STATUS     = '_hall_party_status';

  const TIER_REWARDS = array(
    'small'  => array( 'xp' => 50, 'gp' => 25 ),
    'medium' => array( 'xp' => 150, 'gp' => 75 ),
    'boss'   => array( 'xp' => 400, 'gp' => 200 ),
  );

  const LIST_LIMIT = 50;

  public $action_hooks = array(
    'init'          => array( 'register_cpt', array( 'retire_seen_codes', 20 ) ),
    'rest_api_init' => 'register_routes',
  );

  public function __construct( $plugin_name, $version ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public function register_cpt() {
    register_post_type( self::CPT, array(
      'label'        => 'Hall Parties',
      'public'       => false,
      'show_ui'      => true,
      'show_in_rest' => false,
      'supports'     => array( 'title', 'editor', 'author' ),
    ) );
  }

  /** Family and Company codes made before #8100 may have been seen by outsiders. Runs once per site. */
  public function retire_seen_codes(): void {
    Xophz_Compass_Xp_Party_Sessions::retire_seen_codes();
  }

  public function register_routes() {
    register_rest_route( 'xp/v1', '/parties', array(
      array(
        'methods'             => 'GET',
        'callback'            => array( $this, 'rest_list_parties' ),
        'permission_callback' => '__return_true',
      ),
      array(
        'methods'             => 'POST',
        'callback'            => array( $this, 'rest_create_party' ),
        'permission_callback' => 'is_user_logged_in',
      ),
    ) );

    register_rest_route( 'xp/v1', '/parties/join-code', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_join_by_code' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/join', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_join_party' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/leave', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_leave_party' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)', array(
      'methods'             => array( 'POST', 'PATCH', 'PUT' ),
      'callback'            => array( $this, 'rest_update_party' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/members', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_add_member' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/members/(?P<uid>\d+)', array(
      array(
        'methods'             => array( 'PATCH', 'PUT' ),
        'callback'            => array( $this, 'rest_update_member_role' ),
        'permission_callback' => 'is_user_logged_in',
      ),
      array(
        'methods'             => 'DELETE',
        'callback'            => array( $this, 'rest_remove_member' ),
        'permission_callback' => 'is_user_logged_in',
      ),
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/members/(?P<uid>\d+)/role', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_update_member_role' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/members/(?P<uid>\d+)/remove', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_remove_member' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/events', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_create_event' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/events/(?P<eid>[a-zA-Z0-9_-]+)/rsvp', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_rsvp_event' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/matches', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_log_match' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/milestones', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_add_milestone' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/milestones/(?P<mid>[a-zA-Z0-9_-]+)/complete', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_complete_milestone' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/parties/(?P<id>\d+)/checkin', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_checkin' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/character', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_save_character' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/profile-milestones', array(
      'methods'             => 'GET',
      'callback'            => array( $this, 'rest_list_profile_milestones' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/profile-milestone', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_claim_profile_milestone' ),
      'permission_callback' => 'is_user_logged_in',
    ) );
  }

  public function rest_list_parties( WP_REST_Request $request ) {
    $realm = sanitize_text_field( (string) $request->get_param( 'realm' ) );
    $args  = array(
      'post_type'      => self::CPT,
      'post_status'    => 'publish',
      'posts_per_page' => self::LIST_LIMIT,
      'orderby'        => array( 'date' => 'DESC', 'ID' => 'DESC' ),
    );
    if ( $realm ) {
      $args['meta_query'] = array(
        array( 'key' => self::META_REALM, 'value' => $realm ),
      );
    }

    $posts    = self::visible_parties( $args );
    $links    = Xophz_Compass_Xp_Party_Sprint_Link::linked_sprints( wp_list_pluck( $posts, 'ID' ), get_current_user_id() );
    $response = rest_ensure_response( array(
      'parties' => array_map( function ( $post ) use ( $links ) {
        return self::serialize_party( $post, null, $links );
      }, $posts ),
    ) );
    // The answer depends on who asks, so no cache may hand it to someone else.
    $response->header( 'Cache-Control', 'no-store, private' );
    return $response;
  }

  /** Reads on past parties hidden from the viewer, so they do not shorten the list. */
  private static function visible_parties( array $args ): array {
    $viewer_id = get_current_user_id();
    $visible   = array();
    $page      = 1;
    do {
      $posts = get_posts( array( 'paged' => $page++ ) + $args );
      foreach ( $posts as $post ) {
        if ( self::can_see_party( $post, $viewer_id ) ) {
          $visible[] = $post;
        }
      }
    } while ( count( $visible ) < self::LIST_LIMIT && count( $posts ) === self::LIST_LIMIT );
    return array_slice( $visible, 0, self::LIST_LIMIT );
  }

  public function rest_create_party( WP_REST_Request $request ) {
    $user_id = get_current_user_id();
    $params  = (array) $request->get_json_params();
    $title   = sanitize_text_field( (string) ( $params['title'] ?? '' ) );
    $pitch   = sanitize_textarea_field( (string) ( $params['pitch'] ?? '' ) );
    $realm     = sanitize_text_field( (string) ( $params['realm'] ?? '' ) );
    $archetype = Xophz_Compass_Xp_Party_Sessions::sanitize_archetype( (string) ( $params['archetype'] ?? 'builder' ) );
    $roles     = self::sanitize_string_list( $params['roles'] ?? array() );

    if ( '' === $title ) {
      return new WP_Error( 'missing_title', 'A project title is required.', array( 'status' => 400 ) );
    }

    $post_id = wp_insert_post( array(
      'post_type'    => self::CPT,
      'post_status'  => 'publish',
      'post_author'  => $user_id,
      'post_title'   => $title,
      'post_content' => $pitch,
    ), true );

    if ( is_wp_error( $post_id ) ) {
      return $post_id;
    }

    $lead_role  = ! empty( $roles ) ? $roles[0] : 'Party Lead';
    $members    = array(
      array(
        'user_id'   => $user_id,
        'role'      => $lead_role,
        'joined_at' => gmdate( 'c' ),
      ),
    );
    $milestones = self::sanitize_initial_milestones( $params['milestones'] ?? array(), $user_id );

    update_post_meta( $post_id, self::META_REALM, $realm );
    update_post_meta( $post_id, Xophz_Compass_Xp_Party_Sessions::META_ARCHETYPE, $archetype );
    Xophz_Compass_Xp_Party_Sessions::ensure_invite_code( $post_id );
    update_post_meta( $post_id, self::META_ROLES, $roles );
    update_post_meta( $post_id, self::META_MEMBERS, $members );
    update_post_meta( $post_id, self::META_MILESTONES, $milestones );
    update_post_meta( $post_id, self::META_CHECKINS, array() );
    update_post_meta( $post_id, self::META_STATUS, 'recruiting' );

    self::pay_once( $user_id, 50, 25, 'hog_party_create', (string) $post_id, "{$user_id}_" . current_time( 'Y-m-d' ), 'Party created: ' . $title );
    Xophz_Compass_Xp_Players::modify_stat( $user_id, 'parties_created', 1 );

    return rest_ensure_response( self::serialize_party( get_post( $post_id ) ) );
  }

  public function rest_join_party( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $user_id = get_current_user_id();
    $params  = (array) $request->get_json_params();
    $role    = sanitize_text_field( (string) ( $params['role'] ?? 'Builder' ) );
    self::add_joiner( $party, $user_id, $role ? $role : 'Builder' );

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  /** Puts someone who joined by themselves on the roster. Leaving and rejoining does not pay again. */
  private static function add_joiner( WP_Post $party, int $user_id, string $role ): void {
    $members = self::read_meta_list( $party->ID, self::META_MEMBERS );
    if ( self::is_member( $members, $user_id ) ) {
      return;
    }
    $members[] = array(
      'user_id'   => $user_id,
      'role'      => $role,
      'joined_at' => gmdate( 'c' ),
    );
    update_post_meta( $party->ID, self::META_MEMBERS, $members );

    $is_first_time = self::pay_once( $user_id, 25, 10, 'hog_party_join', (string) $party->ID, "{$party->ID}_{$user_id}", 'Joined party: ' . $party->post_title );
    if ( $is_first_time ) {
      Xophz_Compass_Xp_Players::modify_stat( $user_id, 'parties_joined', 1 );
    }
  }

  /**
   * Pay a party reward once per $key on this site. Party ids repeat across the network, so the site
   * id is part of the stored key.
   *
   * @return bool False when it had been paid before.
   */
  private static function pay_once( int $user_id, int $xp, int $gp, string $source, string $source_id, string $key, string $reason ): bool {
    $stored_key = "{$source}_" . get_current_blog_id() . "_{$key}";
    $paid       = Xophz_Compass_Xp_Hog_Rewards::pay( $user_id, $xp, 0, $gp, $source, $source_id, $stored_key, $reason );
    return ! $paid['duplicate'];
  }

  public function rest_join_by_code( WP_REST_Request $request ) {
    $params = (array) $request->get_json_params();
    $party  = Xophz_Compass_Xp_Party_Sessions::find_party_by_code( (string) ( $params['code'] ?? '' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $user_id = get_current_user_id();
    $role    = sanitize_text_field( (string) ( $params['role'] ?? 'Member' ) );
    self::add_joiner( $party, $user_id, $role ? $role : 'Member' );

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  public function rest_leave_party( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $user_id = get_current_user_id();
    $members = self::read_meta_list( $party->ID, self::META_MEMBERS );
    $next    = array_values( array_filter( $members, function ( $m ) use ( $user_id ) {
      return (int) ( $m['user_id'] ?? 0 ) !== $user_id;
    } ) );
    update_post_meta( $party->ID, self::META_MEMBERS, $next );

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  private static function can_manage_party( WP_Post $party, int $user_id ): bool {
    if ( user_can( $user_id, 'manage_options' ) ) {
      return true;
    }
    return (int) $party->post_author === $user_id;
  }

  /** Members, the leader and admins. Everyone else gets the outsider view of a party. */
  private static function is_insider( WP_Post $party, int $user_id ): bool {
    if ( $user_id <= 0 ) {
      return false;
    }
    return self::is_member( self::read_meta_list( $party->ID, self::META_MEMBERS ), $user_id )
      || self::can_manage_party( $party, $user_id );
  }

  private static function can_see_party( WP_Post $party, int $user_id ): bool {
    return ! Xophz_Compass_Xp_Party_Sessions::is_unlisted( $party->ID ) || self::is_insider( $party, $user_id );
  }

  public function rest_update_party( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }
    $actor_id = get_current_user_id();
    if ( ! self::can_manage_party( $party, $actor_id ) ) {
      return new WP_Error( 'forbidden', 'Only the guild leader or an admin can edit this guild.', array( 'status' => 403 ) );
    }

    $params  = (array) $request->get_json_params();
    $updates = array( 'ID' => $party->ID );
    if ( isset( $params['title'] ) ) {
      $title = sanitize_text_field( (string) $params['title'] );
      if ( '' !== $title ) {
        $updates['post_title'] = $title;
      }
    }
    if ( isset( $params['pitch'] ) ) {
      $updates['post_content'] = sanitize_textarea_field( (string) $params['pitch'] );
    }
    if ( count( $updates ) > 1 ) {
      wp_update_post( $updates );
    }
    if ( isset( $params['realm'] ) ) {
      update_post_meta( $party->ID, self::META_REALM, sanitize_text_field( (string) $params['realm'] ) );
    }
    if ( isset( $params['archetype'] ) ) {
      $arch         = Xophz_Compass_Xp_Party_Sessions::sanitize_archetype( (string) $params['archetype'] );
      $was_unlisted = Xophz_Compass_Xp_Party_Sessions::is_unlisted( $party->ID );
      update_post_meta( $party->ID, Xophz_Compass_Xp_Party_Sessions::META_ARCHETYPE, $arch );
      $goes_private = ! $was_unlisted && Xophz_Compass_Xp_Party_Sessions::is_unlisted( $party->ID );
      if ( $goes_private ) {
        Xophz_Compass_Xp_Party_Sessions::rotate_invite_code( $party->ID );
      }
    }
    if ( isset( $params['status'] ) ) {
      $allowed = array( 'recruiting', 'active', 'completed', 'archived' );
      $status  = sanitize_key( (string) $params['status'] );
      if ( in_array( $status, $allowed, true ) ) {
        update_post_meta( $party->ID, self::META_STATUS, $status );
      }
    }
    if ( isset( $params['roles'] ) && is_array( $params['roles'] ) ) {
      $roles = array_values( array_filter( array_map( 'sanitize_text_field', $params['roles'] ) ) );
      update_post_meta( $party->ID, self::META_ROLES, $roles );
    }

    $fresh = get_post( $party->ID );
    return rest_ensure_response( self::serialize_party( $fresh instanceof WP_Post ? $fresh : $party ) );
  }

  public function rest_add_member( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }
    $actor_id = get_current_user_id();
    if ( ! self::can_manage_party( $party, $actor_id ) ) {
      return new WP_Error( 'forbidden', 'Only the guild leader or an admin can add members.', array( 'status' => 403 ) );
    }

    $params    = (array) $request->get_json_params();
    $target_id = (int) ( $params['user_id'] ?? 0 );
    $role      = sanitize_text_field( (string) ( $params['role'] ?? 'Member' ) );
    if ( $target_id <= 0 || ! get_userdata( $target_id ) ) {
      return new WP_Error( 'invalid_user', 'Selected member was not found.', array( 'status' => 404 ) );
    }

    $members = self::read_meta_list( $party->ID, self::META_MEMBERS );
    if ( ! self::is_member( $members, $target_id ) ) {
      $members[] = array(
        'user_id'   => $target_id,
        'role'      => '' !== $role ? $role : 'Member',
        'joined_at' => gmdate( 'c' ),
      );
      update_post_meta( $party->ID, self::META_MEMBERS, $members );
      Xophz_Compass_Xp_Players::modify_stat( $target_id, 'parties_joined', 1 );
    }

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  public function rest_update_member_role( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }
    $actor_id = get_current_user_id();
    if ( ! self::can_manage_party( $party, $actor_id ) ) {
      return new WP_Error( 'forbidden', 'Only the guild leader or an admin can change member roles.', array( 'status' => 403 ) );
    }

    $target_id = (int) $request->get_param( 'uid' );
    $params    = (array) $request->get_json_params();
    $role      = sanitize_text_field( (string) ( $params['role'] ?? '' ) );
    if ( '' === $role ) {
      return new WP_Error( 'invalid_role', 'Role cannot be empty.', array( 'status' => 400 ) );
    }

    $members = self::read_meta_list( $party->ID, self::META_MEMBERS );
    foreach ( $members as &$member ) {
      if ( (int) ( $member['user_id'] ?? 0 ) === $target_id ) {
        $member['role'] = $role;
      }
    }
    unset( $member );
    update_post_meta( $party->ID, self::META_MEMBERS, $members );

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  public function rest_remove_member( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }
    $actor_id = get_current_user_id();
    if ( ! self::can_manage_party( $party, $actor_id ) ) {
      return new WP_Error( 'forbidden', 'Only the guild leader or an admin can remove members.', array( 'status' => 403 ) );
    }

    $target_id = (int) $request->get_param( 'uid' );
    if ( $target_id === (int) $party->post_author ) {
      return new WP_Error( 'cannot_remove_leader', 'The guild leader cannot be removed.', array( 'status' => 400 ) );
    }

    $members = self::read_meta_list( $party->ID, self::META_MEMBERS );
    $next    = array_values( array_filter( $members, function ( $m ) use ( $target_id ) {
      return (int) ( $m['user_id'] ?? 0 ) !== $target_id;
    } ) );
    update_post_meta( $party->ID, self::META_MEMBERS, $next );
    $was_removed = count( $next ) < count( $members );
    if ( $was_removed ) {
      // They knew the code, so it must not let them straight back in.
      Xophz_Compass_Xp_Party_Sessions::rotate_invite_code( $party->ID );
    }

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  public function rest_create_event( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $user_id = get_current_user_id();
    $members = self::read_meta_list( $party->ID, self::META_MEMBERS );
    if ( ! self::is_member( $members, $user_id ) ) {
      return new WP_Error( 'not_a_member', 'Join the party before scheduling events.', array( 'status' => 403 ) );
    }

    $result = Xophz_Compass_Xp_Party_Sessions::create_event( $party->ID, $user_id, (array) $request->get_json_params() );
    if ( is_wp_error( $result ) ) {
      return $result;
    }

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  public function rest_rsvp_event( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $user_id = get_current_user_id();
    $members = self::read_meta_list( $party->ID, self::META_MEMBERS );
    if ( ! self::is_member( $members, $user_id ) ) {
      return new WP_Error( 'not_a_member', 'Join the party before RSVPing to events.', array( 'status' => 403 ) );
    }

    $params = (array) $request->get_json_params();
    $result = Xophz_Compass_Xp_Party_Sessions::set_rsvp(
      $party->ID,
      $user_id,
      (string) $request->get_param( 'eid' ),
      (string) ( $params['status'] ?? 'going' )
    );
    if ( is_wp_error( $result ) ) {
      return $result;
    }

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  public function rest_log_match( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $user_id = get_current_user_id();
    $members = self::read_meta_list( $party->ID, self::META_MEMBERS );
    if ( ! self::is_member( $members, $user_id ) ) {
      return new WP_Error( 'not_a_member', 'Join the party before logging match stats.', array( 'status' => 403 ) );
    }

    $result = Xophz_Compass_Xp_Party_Sessions::log_match(
      $party->ID,
      $user_id,
      $members,
      (array) $request->get_json_params()
    );
    if ( is_wp_error( $result ) ) {
      return $result;
    }

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  public function rest_add_milestone( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $user_id = get_current_user_id();
    $members = self::read_meta_list( $party->ID, self::META_MEMBERS );
    if ( ! self::is_member( $members, $user_id ) ) {
      return new WP_Error( 'not_a_member', 'Join the party before adding milestones.', array( 'status' => 403 ) );
    }

    $params = (array) $request->get_json_params();
    $title  = sanitize_text_field( (string) ( $params['title'] ?? '' ) );
    $tier   = self::sanitize_tier( (string) ( $params['tier'] ?? 'small' ) );
    if ( '' === $title ) {
      return new WP_Error( 'missing_title', 'Milestone title is required.', array( 'status' => 400 ) );
    }

    $milestones   = self::read_meta_list( $party->ID, self::META_MILESTONES );
    $milestones[] = array(
      'id'           => 'ms_' . substr( md5( uniqid( '', true ) ), 0, 8 ),
      'title'        => $title,
      'tier'         => $tier,
      'xp'           => self::TIER_REWARDS[ $tier ]['xp'],
      'gp'           => self::TIER_REWARDS[ $tier ]['gp'],
      'added_by'     => $user_id,
      'completed'    => false,
      'completed_by' => 0,
      'completed_at' => '',
    );
    update_post_meta( $party->ID, self::META_MILESTONES, $milestones );

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  public function rest_complete_milestone( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $user_id = get_current_user_id();
    $members = self::read_meta_list( $party->ID, self::META_MEMBERS );
    if ( ! self::is_member( $members, $user_id ) ) {
      return new WP_Error( 'not_a_member', 'Only party members can complete milestones.', array( 'status' => 403 ) );
    }

    $mid        = sanitize_text_field( (string) $request->get_param( 'mid' ) );
    $milestones = self::read_meta_list( $party->ID, self::META_MILESTONES );
    $found      = false;

    foreach ( $milestones as &$ms ) {
      if ( ( $ms['id'] ?? '' ) !== $mid ) {
        continue;
      }
      $found = true;
      if ( ! empty( $ms['completed'] ) ) {
        break;
      }
      $ms['completed']    = true;
      $ms['completed_by'] = $user_id;
      $ms['completed_at'] = gmdate( 'c' );

      // Older milestones have no author; they count as the leader's.
      $author_id    = (int) ( $ms['added_by'] ?? $party->post_author );
      $earns_reward = $author_id !== $user_id && count( $members ) >= 2;
      if ( $earns_reward ) {
        self::pay_milestone( $party, $ms, $members );
      }
      break;
    }
    unset( $ms );

    if ( ! $found ) {
      return new WP_Error( 'milestone_not_found', 'Milestone not found.', array( 'status' => 404 ) );
    }

    update_post_meta( $party->ID, self::META_MILESTONES, $milestones );
    self::refresh_party_status( $party->ID, $milestones );

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  /** Pays every member for a completed milestone and counts it as shipped, once each. */
  private static function pay_milestone( WP_Post $party, array $milestone, array $members ): void {
    $reward = self::TIER_REWARDS[ self::sanitize_tier( (string) ( $milestone['tier'] ?? 'small' ) ) ];
    $mid    = (string) $milestone['id'];
    foreach ( $members as $member ) {
      $member_id = (int) ( $member['user_id'] ?? 0 );
      if ( $member_id <= 0 ) {
        continue;
      }
      $is_first_time = self::pay_once( $member_id, $reward['xp'], $reward['gp'], 'hog_party_ms', $mid, "{$party->ID}_{$mid}_{$member_id}", 'Party milestone: ' . (string) ( $milestone['title'] ?? '' ) );
      if ( $is_first_time ) {
        Xophz_Compass_Xp_Players::modify_stat( $member_id, 'shipped', 1 );
      }
    }
  }

  public function rest_checkin( WP_REST_Request $request ) {
    $party = self::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $user_id = get_current_user_id();
    $members = self::read_meta_list( $party->ID, self::META_MEMBERS );
    if ( ! self::is_member( $members, $user_id ) ) {
      return new WP_Error( 'not_a_member', 'Join the party to post a check-in.', array( 'status' => 403 ) );
    }

    $params = (array) $request->get_json_params();
    $note   = sanitize_textarea_field( (string) ( $params['note'] ?? '' ) );
    if ( '' === $note ) {
      return new WP_Error( 'missing_note', 'Check-in note cannot be empty.', array( 'status' => 400 ) );
    }

    $checkin_id = 'chk_' . substr( md5( uniqid( '', true ) ), 0, 8 );
    $checkins   = self::read_meta_list( $party->ID, self::META_CHECKINS );
    $checkins[] = array(
      'id'      => $checkin_id,
      'user_id' => $user_id,
      'note'    => $note,
      'date'    => gmdate( 'c' ),
    );
    $checkins = array_slice( $checkins, -50 );
    update_post_meta( $party->ID, self::META_CHECKINS, $checkins );

    // Every note is kept; only the first in this party each site day pays.
    self::pay_once( $user_id, 15, 5, 'hog_checkin_party', $checkin_id, "{$party->ID}_{$user_id}_" . current_time( 'Y-m-d' ), 'Party check-in: ' . $party->post_title );
    Xophz_Compass_Xp_Players::modify_stat( $user_id, 'checkins', 1 );
    self::advance_streak( $user_id );

    return rest_ensure_response( self::serialize_party( $party ) );
  }

  /**
   * Saves character creation onboarding data (class, mission, skills) and awards one-time starter XP.
   */
  public function rest_save_character( WP_REST_Request $request ) {
    $user_id = get_current_user_id();
    $params  = (array) $request->get_json_params();

    $class   = sanitize_text_field( (string) ( $params['characterClass'] ?? '' ) );
    $mission = sanitize_textarea_field( (string) ( $params['mission'] ?? '' ) );
    $skills  = self::sanitize_string_list( $params['skills'] ?? array() );

    if ( $class ) {
      update_user_meta( $user_id, '_hall_character_class', $class );
    }
    if ( '' !== $mission ) {
      update_user_meta( $user_id, 'youmeos_mission_statement', $mission );
      wp_update_user( array( 'ID' => $user_id, 'description' => $mission ) );
    }
    if ( ! empty( $skills ) ) {
      update_user_meta( $user_id, '_hall_character_skills', $skills );
      if ( class_exists( 'Xophz_Compass_Xp_Skills_Rest' ) ) {
        Xophz_Compass_Xp_Skills_Rest::record_user_skills( $skills );
      }
    }

    $already_onboarded = (bool) get_user_meta( $user_id, '_hall_character_onboarded', true );
    $xp_awarded        = 0;
    if ( ! $already_onboarded ) {
      update_user_meta( $user_id, '_hall_character_onboarded', 1 );
      Xophz_Compass_Xp_Players::add_currency( $user_id, 100, 0, 50 );
      $xp_awarded = 100;
    }

    return rest_ensure_response( array(
      'saved'      => true,
      'xp_awarded' => $xp_awarded,
      'state'      => Xophz_Compass_Xp_Players::get_user_stats( $user_id ),
    ) );
  }

  private static function profile_milestone_catalog(): array {
    return array(
      'character_class' => array( 'xp' => 25, 'gp' => 10, 'label' => 'Character Class Selected' ),
      'mission'         => array( 'xp' => 25, 'gp' => 10, 'label' => 'Mission Statement Declared' ),
      'links'           => array( 'xp' => 25, 'gp' => 10, 'label' => 'Social Handles Linked' ),
      'skills'          => array( 'xp' => 25, 'gp' => 10, 'label' => 'Skills Loadout Equipped' ),
      'stance'          => array( 'xp' => 25, 'gp' => 10, 'label' => 'Stance & Signal Tuned' ),
    );
  }

  public function rest_list_profile_milestones() {
    $user_id = get_current_user_id();
    $raw     = get_user_meta( $user_id, '_hall_profile_milestones', true );
    $claimed = is_array( $raw ) ? array_values( array_unique( array_map( 'strval', $raw ) ) ) : array();
    return rest_ensure_response( array(
      'claimed' => $claimed,
      'catalog' => self::profile_milestone_catalog(),
    ) );
  }

  public function rest_claim_profile_milestone( WP_REST_Request $request ) {
    $user_id   = get_current_user_id();
    $params    = (array) $request->get_json_params();
    $milestone = sanitize_key( (string) ( $params['milestone'] ?? '' ) );
    $catalog   = self::profile_milestone_catalog();

    if ( ! isset( $catalog[ $milestone ] ) ) {
      return new WP_Error( 'invalid_milestone', 'Unknown profile milestone.', array( 'status' => 400 ) );
    }

    $raw     = get_user_meta( $user_id, '_hall_profile_milestones', true );
    $claimed = is_array( $raw ) ? array_values( array_unique( array_map( 'strval', $raw ) ) ) : array();

    $before_stats  = Xophz_Compass_Xp_Players::get_user_stats( $user_id );
    $before_level  = (int) ( $before_stats['level'] ?? 1 );
    $xp_awarded    = 0;
    $gp_awarded    = 0;
    $bonus_awarded = false;
    $awarded       = false;

    if ( ! in_array( $milestone, $claimed, true ) ) {
      $claimed[]  = $milestone;
      $entry      = $catalog[ $milestone ];
      $xp_awarded = (int) $entry['xp'];
      $gp_awarded = (int) $entry['gp'];
      Xophz_Compass_Xp_Players::add_currency( $user_id, $xp_awarded, 0, $gp_awarded );
      $awarded = true;

      $core_keys    = array_keys( $catalog );
      $has_all_core = count( array_intersect( $core_keys, $claimed ) ) === count( $core_keys );
      if ( $has_all_core && ! in_array( 'profile_complete_bonus', $claimed, true ) ) {
        $claimed[]     = 'profile_complete_bonus';
        $xp_awarded   += 50;
        $gp_awarded   += 25;
        $bonus_awarded = true;
        Xophz_Compass_Xp_Players::add_currency( $user_id, 50, 0, 25 );
      }

      update_user_meta( $user_id, '_hall_profile_milestones', array_values( array_unique( $claimed ) ) );
    }

    $after_stats = Xophz_Compass_Xp_Players::get_user_stats( $user_id );
    $after_level = (int) ( $after_stats['level'] ?? $before_level );

    return rest_ensure_response( array(
      'milestone'     => $milestone,
      'awarded'       => $awarded,
      'xp_awarded'    => $xp_awarded,
      'gp_awarded'    => $gp_awarded,
      'bonus_awarded' => $bonus_awarded,
      'leveled_up'    => $after_level > $before_level,
      'new_level'     => $after_level,
      'claimed'       => $claimed,
      'state'         => $after_stats,
    ) );
  }

  /**
   * A party as one viewer may see it (null means the current user). Outsiders get no invite code,
   * check-ins, matches or standings, and upcoming events only, without place, notes or names. The
   * linked Sprint's title is for insiders and people on that Sprint.
   *
   * @param array|null $links Linked Sprints already read for a list (linked_sprints), else null.
   */
  public static function serialize_party( WP_Post $post, ?int $viewer_id = null, ?array $links = null ): array {
    $viewer_id  = $viewer_id ?? get_current_user_id();
    $is_insider = self::is_insider( $post, $viewer_id );
    $members    = self::read_meta_list( $post->ID, self::META_MEMBERS );
    $milestones = self::read_meta_list( $post->ID, self::META_MILESTONES );
    $checkins   = $is_insider ? self::read_meta_list( $post->ID, self::META_CHECKINS ) : array();
    $roles      = self::read_meta_list( $post->ID, self::META_ROLES );
    $realm      = (string) get_post_meta( $post->ID, self::META_REALM, true );
    $status     = (string) get_post_meta( $post->ID, self::META_STATUS, true ) ?: 'recruiting';
    $archetype  = Xophz_Compass_Xp_Party_Sessions::sanitize_archetype(
      (string) get_post_meta( $post->ID, Xophz_Compass_Xp_Party_Sessions::META_ARCHETYPE, true )
    );
    $invite     = $is_insider ? Xophz_Compass_Xp_Party_Sessions::ensure_invite_code( $post->ID ) : '';
    $raw_events = Xophz_Compass_Xp_Party_Sessions::read_list( $post->ID, Xophz_Compass_Xp_Party_Sessions::META_EVENTS );
    $raw_match  = $is_insider ? Xophz_Compass_Xp_Party_Sessions::read_list( $post->ID, Xophz_Compass_Xp_Party_Sessions::META_MATCHES ) : array();
    $hydrated_m = array_map( array( __CLASS__, 'hydrate_member' ), $members );
    $events     = Xophz_Compass_Xp_Party_Sessions::hydrate_events( $raw_events );
    if ( ! $is_insider ) {
      $events = Xophz_Compass_Xp_Party_Sessions::outsider_events( $events, $viewer_id );
    }

    $links         = $links ?? Xophz_Compass_Xp_Party_Sprint_Link::linked_sprints( array( $post->ID ), $viewer_id );
    $link          = $links[ $post->ID ] ?? null;
    $can_see_link  = $link && ( $is_insider || '' !== $link['id'] );

    return array(
      'id'          => (int) $post->ID,
      'leader_id'   => (int) $post->post_author,
      'title'       => (string) $post->post_title,
      'pitch'       => (string) $post->post_content,
      'realm'       => $realm,
      'archetype'   => $archetype,
      'unlisted'    => Xophz_Compass_Xp_Party_Sessions::is_unlisted( $post->ID ),
      'is_member'   => $viewer_id > 0 && self::is_member( $members, $viewer_id ),
      'invite_code' => $invite,
      'status'      => $status,
      'progress'    => Xophz_Compass_Xp_Party_Sprint_Link::combined_progress( $milestones, $link ),
      'linked_sprint' => $can_see_link ? $link : null,
      'roles'       => array_values( $roles ),
      'members'     => $hydrated_m,
      'milestones'  => array_values( $milestones ),
      'checkins'    => array_map( array( __CLASS__, 'hydrate_checkin' ), $checkins ),
      'events'      => $events,
      'matches'     => Xophz_Compass_Xp_Party_Sessions::hydrate_matches( $raw_match ),
      'standings'   => $is_insider ? Xophz_Compass_Xp_Party_Sessions::compute_standings( $hydrated_m, $raw_match ) : array(),
      'created_at'  => (string) $post->post_date_gmt,
    );
  }

  private static function hydrate_member( array $member ): array {
    $uid  = (int) ( $member['user_id'] ?? 0 );
    $user = get_userdata( $uid );
    return array(
      'user_id'   => $uid,
      'name'      => $user ? Xophz_Compass_Xp_Public_Name::for_user( $user ) : 'Unknown',
      'avatar'    => $user ? (string) get_avatar_url( $uid, array( 'size' => 64 ) ) : '',
      'role'      => (string) ( $member['role'] ?? 'Builder' ),
      'joined_at' => (string) ( $member['joined_at'] ?? '' ),
    );
  }

  private static function hydrate_checkin( array $checkin ): array {
    $uid  = (int) ( $checkin['user_id'] ?? 0 );
    $user = get_userdata( $uid );
    return array(
      'id'      => (string) ( $checkin['id'] ?? '' ),
      'user_id' => $uid,
      'name'    => $user ? Xophz_Compass_Xp_Public_Name::for_user( $user ) : 'Unknown',
      'avatar'  => $user ? (string) get_avatar_url( $uid, array( 'size' => 48 ) ) : '',
      'note'    => (string) ( $checkin['note'] ?? '' ),
      'date'    => (string) ( $checkin['date'] ?? '' ),
    );
  }

  /** The party, or the same 404 whether it is missing or unlisted and hidden from the current user. */
  private static function require_party( int $id ) {
    $post      = get_post( $id );
    $is_public = $post && self::CPT === $post->post_type && 'publish' === $post->post_status;
    if ( ! $is_public || ! self::can_see_party( $post, get_current_user_id() ) ) {
      return new WP_Error( 'party_not_found', 'Party not found.', array( 'status' => 404 ) );
    }
    return $post;
  }

  private static function read_meta_list( int $post_id, string $key ): array {
    $raw = get_post_meta( $post_id, $key, true );
    return is_array( $raw ) ? $raw : array();
  }

  private static function is_member( array $members, int $user_id ): bool {
    foreach ( $members as $m ) {
      if ( (int) ( $m['user_id'] ?? 0 ) === $user_id ) {
        return true;
      }
    }
    return false;
  }

  private static function sanitize_tier( string $tier ): string {
    return array_key_exists( $tier, self::TIER_REWARDS ) ? $tier : 'small';
  }

  private static function sanitize_string_list( $raw ): array {
    if ( ! is_array( $raw ) ) {
      return array();
    }
    $clean = array();
    foreach ( $raw as $item ) {
      $text = sanitize_text_field( (string) $item );
      if ( '' !== $text ) {
        $clean[] = $text;
      }
    }
    return array_slice( array_values( array_unique( $clean ) ), 0, 8 );
  }

  private static function sanitize_initial_milestones( $raw, int $author_id ): array {
    if ( ! is_array( $raw ) ) {
      return array();
    }
    $list = array();
    foreach ( array_slice( $raw, 0, 10 ) as $item ) {
      $title = is_array( $item ) ? sanitize_text_field( (string) ( $item['title'] ?? '' ) ) : sanitize_text_field( (string) $item );
      if ( '' === $title ) {
        continue;
      }
      $tier = is_array( $item ) ? self::sanitize_tier( (string) ( $item['tier'] ?? 'small' ) ) : 'small';
      $list[] = array(
        'id'           => 'ms_' . substr( md5( uniqid( '', true ) ), 0, 8 ),
        'title'        => $title,
        'tier'         => $tier,
        'xp'           => self::TIER_REWARDS[ $tier ]['xp'],
        'gp'           => self::TIER_REWARDS[ $tier ]['gp'],
        'added_by'     => $author_id,
        'completed'    => false,
        'completed_by' => 0,
        'completed_at' => '',
      );
    }
    return $list;
  }

  private static function refresh_party_status( int $post_id, array $milestones ): void {
    if ( empty( $milestones ) ) {
      return;
    }
    $link     = Xophz_Compass_Xp_Party_Sprint_Link::linked_sprint_summary( $post_id, 0 );
    $all_done = ! $link || $link['quests_verified'] === $link['quests_total'];
    foreach ( $milestones as $ms ) {
      if ( empty( $ms['completed'] ) ) {
        $all_done = false;
        break;
      }
    }
    update_post_meta( $post_id, self::META_STATUS, $all_done ? 'completed' : 'active' );
  }

  private static function advance_streak( int $user_id ): void {
    $today = gmdate( 'Y-m-d' );
    $last  = (string) get_user_meta( $user_id, '_hall_last_checkin_day', true );
    if ( $last === $today ) {
      return;
    }
    update_user_meta( $user_id, '_hall_last_checkin_day', $today );
    Xophz_Compass_Xp_Players::modify_stat( $user_id, 'streak', 1 );
  }
}
