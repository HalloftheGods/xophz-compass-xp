<?php
/**
 * Who runs a guild's roster: the leader, the Officers they name, and what each may do.
 *
 * Joining lets people type their own role, so role text never carries power. An Officer is a member
 * row with META flag `is_officer`, which only the leader or a site admin can set.
 *
 * Routes, all under /xp/v1/parties/{id}:
 *   POST       /members                 add a member (leader, admin, Officer)
 *   PATCH|PUT  /members/{uid}, POST /members/{uid}/role     change a role (leader, admin)
 *   DELETE     /members/{uid}, POST /members/{uid}/remove   remove a member (leader, admin, Officer)
 *   GET        /candidates?search=      site members who could be added (leader, admin, Officer)
 *   POST       /leader                  hand the guild to another member (leader, admin)
 */
class Xophz_Compass_Xp_Party_Roster {

  const ROLE_OFFICER     = 'Officer';
  const ROLE_LEADER      = 'Guild Leader';
  const ROLE_MEMBER      = 'Member';
  const CANDIDATES_LIMIT = 20;
  const SEARCH_PAGE      = 100;

  public $action_hooks = array(
    'rest_api_init' => 'register_routes',
  );

  public function __construct( $plugin_name = '', $version = '' ) {}

  public function register_routes() {
    $party  = '/parties/(?P<id>\d+)';
    $member = $party . '/members/(?P<uid>\d+)';
    $routes = array(
      array( "{$party}/members", 'POST', 'rest_add_member' ),
      array( $member, array( 'PATCH', 'PUT' ), 'rest_update_member_role' ),
      array( $member, 'DELETE', 'rest_remove_member' ),
      array( "{$member}/role", 'POST', 'rest_update_member_role' ),
      array( "{$member}/remove", 'POST', 'rest_remove_member' ),
      array( "{$party}/candidates", 'GET', 'rest_search_candidates' ),
      array( "{$party}/leader", 'POST', 'rest_transfer_leadership' ),
    );
    foreach ( $routes as list( $path, $methods, $callback ) ) {
      register_rest_route( 'xp/v1', $path, array(
        'methods'             => $methods,
        'callback'            => array( $this, $callback ),
        'permission_callback' => 'is_user_logged_in',
      ) );
    }
  }

  public static function is_officer( array $members, int $user_id ): bool {
    $row = self::find( $members, $user_id );
    return $row && ! empty( $row['is_officer'] );
  }

  /** The role to show. "Officer" and "Guild Leader" appear only for people who really are one. */
  public static function display_role( array $member, int $leader_id ): string {
    $role = (string) ( $member['role'] ?? 'Builder' );
    if ( (int) ( $member['user_id'] ?? 0 ) === $leader_id ) {
      return self::is_role( $role, self::ROLE_OFFICER ) ? self::ROLE_LEADER : $role;
    }
    if ( ! empty( $member['is_officer'] ) ) {
      return self::ROLE_OFFICER;
    }
    return self::is_reserved( $role ) ? self::ROLE_MEMBER : $role;
  }

  public function rest_add_member( WP_REST_Request $request ) {
    $party = self::party_for_roster( $request, 'Only the guild leader, an Officer or an admin can add members.' );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $params    = (array) $request->get_json_params();
    $target_id = (int) ( $params['user_id'] ?? 0 );
    $role      = sanitize_text_field( (string) ( $params['role'] ?? '' ) );
    if ( $target_id <= 0 || ! get_userdata( $target_id ) ) {
      return new WP_Error( 'invalid_user', 'Selected member was not found.', array( 'status' => 404 ) );
    }

    $grant = self::grant( $party, $target_id, '' !== $role ? $role : self::ROLE_MEMBER );
    if ( is_wp_error( $grant ) ) {
      return $grant;
    }

    $members = self::members( $party );
    if ( ! self::find( $members, $target_id ) ) {
      $members[] = array( 'user_id' => $target_id, 'joined_at' => gmdate( 'c' ) ) + $grant;
      self::save( $party, $members );
      Xophz_Compass_Xp_Players::modify_stat( $target_id, 'parties_joined', 1 );
    }

    return rest_ensure_response( Xophz_Compass_Xp_Parties::serialize_party( $party ) );
  }

  public function rest_update_member_role( WP_REST_Request $request ) {
    $party = self::party_for_leader( $request, 'Only the guild leader or an admin can change member roles.' );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $target_id = (int) $request->get_param( 'uid' );
    $params    = (array) $request->get_json_params();
    $role      = sanitize_text_field( (string) ( $params['role'] ?? '' ) );
    if ( '' === $role ) {
      return new WP_Error( 'invalid_role', 'Role cannot be empty.', array( 'status' => 400 ) );
    }
    $members = self::members( $party );
    if ( ! self::find( $members, $target_id ) ) {
      return self::not_a_member();
    }
    $grant = self::grant( $party, $target_id, $role );
    if ( is_wp_error( $grant ) ) {
      return $grant;
    }

    self::save( $party, array_map( function ( $member ) use ( $target_id, $grant ) {
      return (int) ( $member['user_id'] ?? 0 ) === $target_id ? array_merge( $member, $grant ) : $member;
    }, $members ) );

    return rest_ensure_response( Xophz_Compass_Xp_Parties::serialize_party( $party ) );
  }

  public function rest_remove_member( WP_REST_Request $request ) {
    $party = self::party_for_roster( $request, 'Only the guild leader, an Officer or an admin can remove members.' );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $target_id = (int) $request->get_param( 'uid' );
    if ( $target_id === (int) $party->post_author ) {
      return new WP_Error( 'cannot_remove_leader', 'The guild leader cannot be removed.', array( 'status' => 400 ) );
    }
    $members = self::members( $party );
    if ( self::is_officer( $members, $target_id ) && ! self::is_run_by_viewer( $party ) ) {
      return new WP_Error( 'forbidden', 'Only the guild leader or an admin can remove an Officer.', array( 'status' => 403 ) );
    }

    $next = array_values( array_filter( $members, function ( $member ) use ( $target_id ) {
      return (int) ( $member['user_id'] ?? 0 ) !== $target_id;
    } ) );
    self::save( $party, $next );
    $was_removed = count( $next ) < count( $members );
    if ( $was_removed ) {
      // They knew the code, so it must not let them straight back in.
      Xophz_Compass_Xp_Party_Sessions::rotate_invite_code( $party->ID );
    }

    return rest_ensure_response( Xophz_Compass_Xp_Parties::serialize_party( $party ) );
  }

  /** Members of this site who are not in the guild yet, by the name or handle others see. */
  public function rest_search_candidates( WP_REST_Request $request ) {
    $party = self::party_for_roster( $request, 'Only the guild leader, an Officer or an admin can look for members to add.' );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $needle = trim( sanitize_text_field( (string) $request->get_param( 'search' ) ) );
    $args   = array(
      'exclude' => array_map( 'intval', wp_list_pluck( self::members( $party ), 'user_id' ) ),
      'orderby' => 'display_name',
      'order'   => 'ASC',
    );
    $found = array();
    if ( '' === $needle ) {
      self::collect( $found, $args, $needle );
    } else {
      self::collect( $found, $args + array( 'search' => "*{$needle}*", 'search_columns' => array( 'display_name', 'user_login', 'user_nicename' ) ), $needle );
      // Someone whose display name is an email address is shown by their nickname.
      self::collect( $found, $args + array( 'meta_query' => array( array( 'key' => 'nickname', 'value' => $needle, 'compare' => 'LIKE' ) ) ), $needle );
    }

    $response = rest_ensure_response( array(
      'candidates' => array_values( array_slice( $found, 0, self::CANDIDATES_LIMIT, true ) ),
      'has_more'   => count( $found ) > self::CANDIDATES_LIMIT,
    ) );
    $response->header( 'Cache-Control', 'no-store, private' );
    return $response;
  }

  public function rest_transfer_leadership( WP_REST_Request $request ) {
    $party = self::party_for_leader( $request, 'Only the guild leader or an admin can hand over this guild.' );
    if ( is_wp_error( $party ) ) {
      return $party;
    }

    $params    = (array) $request->get_json_params();
    $target_id = (int) ( $params['user_id'] ?? 0 );
    $old_id    = (int) $party->post_author;
    if ( $target_id === $old_id ) {
      return new WP_Error( 'already_leader', 'They already lead this guild.', array( 'status' => 400 ) );
    }
    $members = self::members( $party );
    if ( ! self::find( $members, $target_id ) || ! get_userdata( $target_id ) ) {
      return self::not_a_member();
    }

    // Milestones from before authors were stored count as the leader's, so pin them to the old one.
    $milestones = get_post_meta( $party->ID, Xophz_Compass_Xp_Parties::META_MILESTONES, true );
    if ( is_array( $milestones ) && $milestones ) {
      update_post_meta( $party->ID, Xophz_Compass_Xp_Parties::META_MILESTONES, array_map( function ( $milestone ) use ( $old_id ) {
        return $milestone + array( 'added_by' => $old_id );
      }, $milestones ) );
    }

    $saved = wp_update_post( array( 'ID' => $party->ID, 'post_author' => $target_id ), true );
    if ( is_wp_error( $saved ) ) {
      return $saved;
    }
    // Neither of them is an Officer now: one leads, the other is a plain member.
    self::save( $party, array_map( function ( $member ) use ( $target_id, $old_id ) {
      if ( in_array( (int) ( $member['user_id'] ?? 0 ), array( $target_id, $old_id ), true ) ) {
        unset( $member['is_officer'] );
      }
      return $member;
    }, $members ) );

    return rest_ensure_response( Xophz_Compass_Xp_Parties::serialize_party( get_post( $party->ID ) ) );
  }

  /** The role fields to store for someone, or why the viewer may not give them that role. */
  private static function grant( WP_Post $party, int $target_id, string $role ) {
    $is_leader = $target_id === (int) $party->post_author;
    if ( self::is_role( $role, self::ROLE_LEADER ) && ! $is_leader ) {
      return new WP_Error( 'invalid_role', 'Hand the guild over to make someone its leader.', array( 'status' => 400 ) );
    }
    $is_officer = self::is_role( $role, self::ROLE_OFFICER );
    if ( $is_officer && $is_leader ) {
      return new WP_Error( 'invalid_role', 'The guild leader already has every Officer power.', array( 'status' => 400 ) );
    }
    if ( $is_officer && ! self::is_run_by_viewer( $party ) ) {
      return new WP_Error( 'forbidden', 'Only the guild leader or an admin can name an Officer.', array( 'status' => 403 ) );
    }
    return array( 'role' => $is_officer ? self::ROLE_OFFICER : $role, 'is_officer' => $is_officer );
  }

  /** Adds matching users to $found, keyed by id, until there is one more than fits in an answer. */
  private static function collect( array &$found, array $args, string $needle ): void {
    $page = 1;
    do {
      $users = get_users( $args + array( 'number' => self::SEARCH_PAGE, 'paged' => $page++ ) );
      foreach ( $users as $user ) {
        $name   = Xophz_Compass_Xp_Public_Name::for_user( $user );
        $handle = Xophz_Compass_Xp_Public_Handle::for_user( $user );
        // The query also sees logins, which can be email addresses. Match only what others can see.
        $is_match = '' === $needle || false !== mb_stripos( $name, $needle ) || false !== mb_stripos( $handle, $needle );
        if ( ! $is_match || isset( $found[ $user->ID ] ) ) {
          continue;
        }
        $found[ $user->ID ] = array(
          'user_id'      => (int) $user->ID,
          'display_name' => $name,
          'slug'         => $handle,
          'level'        => (int) ( Xophz_Compass_Xp_Players::get_user_stats( $user->ID )['level'] ?? 1 ),
        );
        if ( count( $found ) > self::CANDIDATES_LIMIT ) {
          return;
        }
      }
    } while ( count( $users ) === self::SEARCH_PAGE );
  }

  /** The guild, if the viewer leads it or is a site admin. */
  private static function party_for_leader( WP_REST_Request $request, string $refusal ) {
    $party = Xophz_Compass_Xp_Parties::require_party( (int) $request->get_param( 'id' ) );
    if ( is_wp_error( $party ) || self::is_run_by_viewer( $party ) ) {
      return $party;
    }
    return new WP_Error( 'forbidden', $refusal, array( 'status' => 403 ) );
  }

  /** The guild, if the viewer leads it, is one of its Officers or is a site admin. */
  private static function party_for_roster( WP_REST_Request $request, string $refusal ) {
    $party = Xophz_Compass_Xp_Parties::require_party( (int) $request->get_param( 'id' ) );
    if ( ! is_wp_error( $party ) && self::is_officer( self::members( $party ), get_current_user_id() ) ) {
      return $party;
    }
    return self::party_for_leader( $request, $refusal );
  }

  private static function is_run_by_viewer( WP_Post $party ): bool {
    return Xophz_Compass_Xp_Parties::can_manage_party( $party, get_current_user_id() );
  }

  private static function not_a_member(): WP_Error {
    return new WP_Error( 'member_not_found', 'They are not in this guild.', array( 'status' => 404 ) );
  }

  private static function is_reserved( string $role ): bool {
    return self::is_role( $role, self::ROLE_OFFICER ) || self::is_role( $role, self::ROLE_LEADER );
  }

  private static function is_role( string $role, string $known ): bool {
    return 0 === strcasecmp( trim( $role ), $known );
  }

  private static function find( array $members, int $user_id ): ?array {
    foreach ( $members as $member ) {
      if ( (int) ( $member['user_id'] ?? 0 ) === $user_id ) {
        return $member;
      }
    }
    return null;
  }

  private static function members( WP_Post $party ): array {
    $members = get_post_meta( $party->ID, Xophz_Compass_Xp_Parties::META_MEMBERS, true );
    return is_array( $members ) ? $members : array();
  }

  private static function save( WP_Post $party, array $members ): void {
    update_post_meta( $party->ID, Xophz_Compass_Xp_Parties::META_MEMBERS, $members );
  }
}
