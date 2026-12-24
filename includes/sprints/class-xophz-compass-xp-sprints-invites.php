<?php

/**
 * Role-scoped Summon invites for Hall of the Gods Sprints.
 *
 * A lead mints a token tied to one Sprint and one role, with a use cap and an expiry. Whoever
 * redeems it joins that Sprint with exactly that role: the role is never read from the redeemer's
 * request. Redeeming when already on the roster consumes nothing and changes no role. An invite for
 * a Pact seat is single use, and also gives the redeemer that seat.
 *
 * Routes (xp/v1):
 *   GET    /sprints/{id}/invites          lead: active invites
 *   POST   /sprints/{id}/invites          lead: { role, max_uses (0 = unlimited), expires_in_days, seat_id }
 *   POST   /sprints/{id}/invites/{token}/revoke  lead: revoke (POST: the app's REST client has no DELETE)
 *   GET    /invites/{token}               anyone: preview (Sprint title, Realm, role, inviter)
 *   POST   /invites/{token}/redeem        logged in: join
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Sprints_Invites {

  const REST_NAMESPACE      = 'xp/v1';
  const DEFAULT_EXPIRY_DAYS = 7;
  const MAX_EXPIRY_DAYS     = 90;
  const MAX_USES_CAP        = 100;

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
    $logged_in = static function () {
      return is_user_logged_in();
    };
    $id    = '(?P<id>[a-zA-Z0-9_-]+)';
    $token = '(?P<token>[a-zA-Z0-9_-]+)';

    register_rest_route( self::REST_NAMESPACE, "/sprints/{$id}/invites", array(
      array(
        'methods'             => 'GET',
        'callback'            => array( $this, 'rest_list' ),
        'permission_callback' => $logged_in,
      ),
      array(
        'methods'             => 'POST',
        'callback'            => array( $this, 'rest_create' ),
        'permission_callback' => $logged_in,
      ),
    ) );

    register_rest_route( self::REST_NAMESPACE, "/sprints/{$id}/invites/{$token}/revoke", array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_revoke' ),
      'permission_callback' => $logged_in,
    ) );

    register_rest_route( self::REST_NAMESPACE, "/invites/{$token}", array(
      'methods'             => 'GET',
      'callback'            => array( $this, 'rest_preview' ),
      'permission_callback' => '__return_true',
    ) );

    register_rest_route( self::REST_NAMESPACE, "/invites/{$token}/redeem", array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_redeem' ),
      'permission_callback' => $logged_in,
    ) );
  }

  // ---------------------------------------------------------------- store

  public static function generate_token(): string {
    return bin2hex( random_bytes( 16 ) );
  }

  public static function get_invite( string $token ): ?array {
    $token = trim( $token );
    if ( $token === '' ) {
      return null;
    }
    global $wpdb;
    $t   = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $row = $wpdb->get_row(
      $wpdb->prepare( "SELECT * FROM {$t['sprint_invites']} WHERE token = %s", $token ),
      ARRAY_A
    );
    return is_array( $row ) ? $row : null;
  }

  /** Why an invite can no longer be used, or '' when it still can. */
  public static function unusable_reason( array $invite ): string {
    if ( ! empty( $invite['revoked_at'] ) ) {
      return 'revoked';
    }
    if ( ! empty( $invite['expires_at'] ) && strtotime( $invite['expires_at'] ) <= strtotime( current_time( 'mysql' ) ) ) {
      return 'expired';
    }
    $max = (int) $invite['max_uses'];
    if ( $max > 0 && (int) $invite['uses'] >= $max ) {
      return 'used_up';
    }
    return '';
  }

  public static function create( string $sprint_id, int $created_by, array $input ): array {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();

    $role     = Xophz_Compass_Xp_Sprints_Store::sanitize_member_role( (string) ( $input['role'] ?? 'member' ) );
    $seat_id  = (string) ( $input['seat_id'] ?? '' );
    $max_uses = '' !== $seat_id ? 1 : max( 0, min( self::MAX_USES_CAP, (int) ( $input['max_uses'] ?? 1 ) ) );
    $days     = (int) ( $input['expires_in_days'] ?? self::DEFAULT_EXPIRY_DAYS );
    $days     = max( 1, min( self::MAX_EXPIRY_DAYS, $days ) );
    $now      = current_time( 'mysql' );

    $row = array(
      'token'      => self::generate_token(),
      'sprint_id'  => $sprint_id,
      'role'       => $role,
      'seat_id'    => $seat_id,
      'max_uses'   => $max_uses,
      'uses'       => 0,
      'expires_at' => gmdate( 'Y-m-d H:i:s', strtotime( $now ) + $days * DAY_IN_SECONDS ),
      'revoked_at' => null,
      'created_by' => $created_by,
      'created_at' => $now,
    );
    $wpdb->insert( $t['sprint_invites'], $row, array( '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s' ) );

    return self::format( $row );
  }

  public static function list_active( string $sprint_id ): array {
    global $wpdb;
    $t    = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $rows = $wpdb->get_results(
      $wpdb->prepare( "SELECT * FROM {$t['sprint_invites']} WHERE sprint_id = %s ORDER BY created_at DESC", $sprint_id ),
      ARRAY_A
    );
    $active = array();
    foreach ( is_array( $rows ) ? $rows : array() as $row ) {
      if ( self::unusable_reason( $row ) === '' ) {
        $active[] = self::format( $row );
      }
    }
    return $active;
  }

  /**
   * Add the user to the Sprint roster with the given role. An existing member keeps their role.
   *
   * @return bool|WP_Error True when a new roster row was written.
   */
  public static function join( array $sprint_row, int $user_id, string $role ) {
    $sprint_id = (string) $sprint_row['id'];
    if ( Xophz_Compass_Xp_Sprints_Access::is_member( $sprint_id, $user_id ) ) {
      return false;
    }
    $joined = Xophz_Compass_Xp_Pacts_Chronicle::transact( $sprint_id, function () use ( $sprint_id, $user_id, $role ) {
      return self::add_to_roster( $sprint_id, $user_id, $role );
    } );
    if ( true === $joined ) {
      self::welcome( $sprint_id, $user_id, $role );
    }
    return $joined;
  }

  /** Runs inside Chronicle::transact. False when they are already on the roster. */
  private static function add_to_roster( string $sprint_id, int $user_id, string $role ): bool {
    if ( Xophz_Compass_Xp_Sprints_Access::is_member( $sprint_id, $user_id ) ) {
      return false;
    }
    global $wpdb;
    $t    = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $role = Xophz_Compass_Xp_Sprints_Store::sanitize_member_role( $role );
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->insert(
      $t['sprint_members'],
      array( 'sprint_id' => $sprint_id, 'user_id' => $user_id, 'role' => $role, 'payout_split_percent' => 0, 'joined_at' => current_time( 'mysql' ) )
    ) );
    Xophz_Compass_Xp_Pacts_Chronicle::append( $sprint_id, $user_id, 'joined', array( 'user_id' => $user_id, 'role' => $role ) );
    return true;
  }

  private static function welcome( string $sprint_id, int $user_id, string $role ): void {
    // Viral loop: every summoned guest automatically receives a free personal Realm.
    Xophz_Compass_Xp_Sprints_Store::ensure_personal_realm( $user_id );
    do_action( 'xophz_hog_sprint_summoned', $sprint_id, $user_id, $role );
  }

  /**
   * Redeem a token for the user. The use is claimed with one conditional UPDATE, so two people
   * racing for a single-use link cannot both get in.
   *
   * @return WP_REST_Response|WP_Error The hydrated Sprint, or why the token was refused.
   */
  public static function redeem( string $token, int $user_id ) {
    $invite = self::get_invite( $token );
    if ( ! $invite ) {
      return new WP_Error( 'invalid_code', 'Summon link not found.', array( 'status' => 404 ) );
    }
    $row = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( (string) $invite['sprint_id'] );
    if ( ! $row ) {
      return new WP_Error( 'invalid_code', 'Summon link not found.', array( 'status' => 404 ) );
    }

    $sprint_id = (string) $row['id'];
    $seat_id   = (string) $invite['seat_id'];
    $has_it    = '' === $seat_id
      ? Xophz_Compass_Xp_Sprints_Access::is_member( $sprint_id, $user_id )
      : Xophz_Compass_Xp_Pacts_Seats::of_user( $sprint_id, $user_id ) === $seat_id;
    if ( $has_it ) {
      return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, $user_id ) );
    }

    $reason = self::unusable_reason( $invite );
    if ( $reason !== '' ) {
      return self::gone( $reason );
    }

    // The claim, the roster row and the seat are saved together, so a refused seat spends nothing.
    $joined = Xophz_Compass_Xp_Pacts_Chronicle::transact( $sprint_id, function () use ( $invite, $sprint_id, $seat_id, $user_id ) {
      if ( ! self::claim_use( $invite ) ) {
        return self::gone( 'used_up' );
      }
      $is_new = self::add_to_roster( $sprint_id, $user_id, (string) $invite['role'] );
      $seated = '' === $seat_id ? true : Xophz_Compass_Xp_Pacts_Seats::seat_user( $sprint_id, $seat_id, $user_id, $user_id );
      return is_wp_error( $seated ) ? $seated : $is_new;
    } );
    if ( is_wp_error( $joined ) ) {
      return $joined;
    }
    if ( $joined ) {
      self::welcome( $sprint_id, $user_id, (string) $invite['role'] );
    }
    return rest_ensure_response( Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( $row, $user_id ) );
  }

  private static function claim_use( array $invite ): bool {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
    return 1 === (int) $wpdb->query(
      $wpdb->prepare(
        "UPDATE {$t['sprint_invites']} SET uses = uses + 1
         WHERE token = %s AND revoked_at IS NULL
           AND ( expires_at IS NULL OR expires_at > %s )
           AND ( max_uses = 0 OR uses < max_uses )",
        (string) $invite['token'],
        current_time( 'mysql' )
      )
    );
  }

  private static function gone( string $reason ): WP_Error {
    $messages = array(
      'revoked' => 'This Summon link was revoked.',
      'expired' => 'This Summon link has expired.',
      'used_up' => 'This Summon link has already been used.',
    );
    return new WP_Error( 'invite_' . $reason, $messages[ $reason ] ?? 'This Summon link is no longer valid.', array( 'status' => 410 ) );
  }

  private static function format( array $row ): array {
    return array(
      'token'      => (string) $row['token'],
      'sprint_id'  => (string) $row['sprint_id'],
      'role'       => (string) $row['role'],
      'seat_id'    => (string) $row['seat_id'],
      'max_uses'   => (int) $row['max_uses'],
      'uses'       => (int) $row['uses'],
      'expires_at' => $row['expires_at'] ? (string) $row['expires_at'] : null,
      'created_by' => (int) $row['created_by'],
      'created_at' => (string) $row['created_at'],
    );
  }

  // ----------------------------------------------------------------- REST

  public function rest_list( WP_REST_Request $request ) {
    $access = Xophz_Compass_Xp_Sprints_Access::require_role( (string) $request->get_param( 'id' ), array( 'lead' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    return rest_ensure_response( array( 'invites' => self::list_active( (string) $access['row']['id'] ) ) );
  }

  public function rest_create( WP_REST_Request $request ) {
    $access = Xophz_Compass_Xp_Sprints_Access::require_role( (string) $request->get_param( 'id' ), array( 'lead' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    if ( Xophz_Compass_Xp_Pacts_Chronicle::is_finished( $access['row'] ) ) {
      return Xophz_Compass_Xp_Pacts_Chronicle::finished_error();
    }
    $params  = $request->get_json_params() ?: $request->get_params();
    $params  = is_array( $params ) ? $params : array();
    $seat_id = (string) ( $params['seat_id'] ?? '' );
    $seat    = '' !== $seat_id ? Xophz_Compass_Xp_Pacts_Seats::get( (string) $access['row']['id'], $seat_id ) : null;
    if ( '' !== $seat_id && ! $seat ) {
      return Xophz_Compass_Xp_Pacts_Seats::not_found_error();
    }
    if ( $seat && null !== $seat['user_id'] ) {
      return Xophz_Compass_Xp_Pacts_Seats::taken_error();
    }
    return rest_ensure_response( self::create( (string) $access['row']['id'], get_current_user_id(), $params ) );
  }

  public function rest_revoke( WP_REST_Request $request ) {
    $access = Xophz_Compass_Xp_Sprints_Access::require_role( (string) $request->get_param( 'id' ), array( 'lead' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $invite = self::get_invite( (string) $request->get_param( 'token' ) );
    if ( ! $invite || $invite['sprint_id'] !== $access['row']['id'] ) {
      return new WP_Error( 'invalid_code', 'Summon link not found.', array( 'status' => 404 ) );
    }

    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $wpdb->update(
      $t['sprint_invites'],
      array( 'revoked_at' => current_time( 'mysql' ) ),
      array( 'token' => $invite['token'] ),
      array( '%s' ),
      array( '%s' )
    );
    return rest_ensure_response( array( 'revoked' => true, 'token' => $invite['token'] ) );
  }

  /** What a join page shows before sign-in: enough to recognise the invite, nothing more. */
  public function rest_preview( WP_REST_Request $request ) {
    $invite = self::get_invite( (string) $request->get_param( 'token' ) );
    $row    = $invite ? Xophz_Compass_Xp_Sprints_Store::get_sprint_row( (string) $invite['sprint_id'] ) : null;
    if ( ! $invite || ! $row ) {
      return new WP_Error( 'invalid_code', 'Summon link not found.', array( 'status' => 404 ) );
    }
    $reason = self::unusable_reason( $invite );
    if ( $reason !== '' ) {
      return self::gone( $reason );
    }

    $realm   = Xophz_Compass_Xp_Sprints_Store::get_realm( (string) $row['realm_id'] );
    $inviter = get_userdata( (int) $invite['created_by'] );
    return rest_ensure_response(
      array(
        'sprint_title' => (string) $row['title'],
        'realm_name'   => $realm ? (string) $realm['name'] : '',
        'ui_mode'      => $realm ? (string) $realm['ui_mode'] : 'tactical',
        'role'         => (string) $invite['role'],
        'inviter_name' => $inviter ? Xophz_Compass_Xp_Public_Name::for_user( $inviter ) : '',
        'expires_at'   => $invite['expires_at'] ? (string) $invite['expires_at'] : null,
      )
    );
  }

  public function rest_redeem( WP_REST_Request $request ) {
    return self::redeem( (string) $request->get_param( 'token' ), get_current_user_id() );
  }
}
