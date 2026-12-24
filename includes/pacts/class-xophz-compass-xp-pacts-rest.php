<?php

/**
 * REST API endpoints for Pacts under /xp/v1/sprints/{id}.
 *
 * Every change runs in one Chronicle transaction: lock the Pact, ask Rules, act, record.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Rest {

  const REST_NAMESPACE = 'xp/v1';
  const SPRINT         = '/sprints/(?P<id>[a-zA-Z0-9_-]+)';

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
    $this->route( 'GET', '/pact-kits', 'rest_kits' );
    $this->route( 'GET', self::SPRINT . '/terms', 'rest_terms' );
    $this->route( 'POST', self::SPRINT . '/terms', 'rest_save_terms' );
    $this->route( 'GET', self::SPRINT . '/terms/(?P<version>[0-9]+)', 'rest_terms_version' );
    $this->route( 'POST', self::SPRINT . '/terms/offer', 'rest_offer' );
    $this->route( 'POST', self::SPRINT . '/terms/withdraw', 'rest_withdraw' );
    $this->route( 'POST', self::SPRINT . '/seal', 'rest_seal' );
    $this->route( 'POST', self::SPRINT . '/decline', 'rest_decline' );
    $this->route( 'POST', self::SPRINT . '/write-up', 'rest_write_up' );
    $this->route( 'GET', self::SPRINT . '/record', 'rest_record' );
    $this->route( 'POST', self::SPRINT . '/disputes', 'rest_open_dispute' );
    foreach ( array( 'propose', 'accept', 'withdraw' ) as $action ) {
      $this->route( 'POST', self::SPRINT . '/disputes/(?P<did>[a-zA-Z0-9_-]+)/' . $action, "rest_{$action}_dispute" );
    }
    $this->route( 'POST', self::SPRINT . '/outcome', 'rest_confirm_outcome' );
    $this->route( 'POST', self::SPRINT . '/close', 'rest_close' );
    $this->route( 'POST', self::SPRINT . '/end', 'rest_end' );
    $this->route( 'POST', self::SPRINT . '/seats/(?P<seat>[a-z0-9_-]+)/clear', 'rest_clear_seat' );
    $this->route( 'GET', self::SPRINT . '/chronicle', 'rest_chronicle' );
    $this->route( 'GET', self::SPRINT . '/chronicle/verify', 'rest_verify_chronicle' );
  }

  private function route( string $method, string $path, string $callback ): void {
    register_rest_route( self::REST_NAMESPACE, $path, array(
      'methods'             => $method,
      'callback'            => array( $this, $callback ),
      'permission_callback' => 'is_user_logged_in',
    ) );
  }

  private static function params( WP_REST_Request $request ): array {
    $params = $request->get_json_params();
    return is_array( $params ) ? $params : array();
  }

  /** Agreeing is something a person does while signed in, never an API key or application password. */
  private static function session_error( WP_REST_Request $request ): ?WP_Error {
    $is_remote = Xophz_Compass_Xp_Key_Scopes::is_key_request( $request ) || null !== rest_get_authenticated_app_password();
    return $is_remote ? new WP_Error( 'key_session_required', 'Sign in to the Hall to do this yourself.', array( 'status' => 403 ) ) : null;
  }

  /** change(), for things only a person signed in to the Hall can do. */
  private static function change_in_person( WP_REST_Request $request, string $action, callable $work ) {
    return self::session_error( $request ) ?? self::change( $request, $action, $work );
  }

  /**
   * Let someone with a role on the Pact change it, if the rules allow $action.
   *
   * @param string   $action '' when $work asks the rules itself.
   * @param callable $work   Gets the locked row and the rule state; returns a WP_Error to undo.
   * @return true|WP_Error
   */
  private static function change( WP_REST_Request $request, string $action, callable $work ) {
    $sprint_id = (string) $request->get_param( 'id' );
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $result = Xophz_Compass_Xp_Pacts_Chronicle::transact( $sprint_id, function ( array $row ) use ( $action, $work ) {
      $state = Xophz_Compass_Xp_Pacts_Rules::state( $row, get_current_user_id() );
      $refusal = '' === $action ? null : Xophz_Compass_Xp_Pacts_Rules::refusal( $state, $action );
      return $refusal ?? $work( $row, $state );
    } );
    return is_wp_error( $result ) ? $result : true;
  }

  // ------------------------------------------------------------------- terms

  public function rest_kits() {
    return rest_ensure_response( array( 'kits' => Xophz_Compass_Xp_Pacts_Kits::all() ) );
  }

  public function rest_terms( WP_REST_Request $request ) {
    $access = Xophz_Compass_Xp_Sprints_Access::require_role( (string) $request->get_param( 'id' ) );
    return is_wp_error( $access ) ? $access : self::terms_response( (string) $access['row']['id'] );
  }

  private static function terms_response( string $sprint_id ): WP_REST_Response {
    $row     = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $sprint_id );
    $state   = Xophz_Compass_Xp_Pacts_Rules::state( $row, get_current_user_id() );
    $current = Xophz_Compass_Xp_Pacts_Terms::current( $sprint_id );
    $open    = Xophz_Compass_Xp_Pacts_Rules::sees_open( $state ) ? $current['open'] : null;
    return rest_ensure_response( array(
      'sealed'  => $current['sealed'],
      'open'    => $open,
      'changes' => $open && $current['sealed'] ? Xophz_Compass_Xp_Pacts_Terms::diff( $current['sealed']['terms'], $open['terms'] ) : array(),
      'seats'   => self::seats( $state ),
      'can'     => Xophz_Compass_Xp_Pacts_Rules::can( $state ),
    ) );
  }

  /** The table as people see it. `sealed` is about the offered version, or the one in force. */
  public static function seats( array $state ): array {
    $row     = $state['row'];
    $version = (int) $row['offered_version'] ?: (int) $row['sealed_version'];
    $is_lead = 'lead' === $state['role'] && ! Xophz_Compass_Xp_Pacts_Chronicle::is_finished( $row );
    return array_map( function ( $seat ) use ( $state, $row, $version, $is_lead ) {
      $user_id  = (int) $seat['user_id'];
      $seal     = $state['seals'][ $version ][ $seat['seat_id'] ] ?? null;
      $is_bound = $seal || ( (int) $row['sealed_version'] > 0 && ! (int) $seat['is_pending'] );
      return array(
        'id'         => (string) $seat['seat_id'],
        'label'      => (string) $seat['label'],
        'user_id'    => $user_id,
        'name'       => $user_id ? Xophz_Compass_Xp_Sprints_Store::public_name( $user_id ) : '',
        'is_pending' => (bool) (int) $seat['is_pending'],
        'sealed'     => null !== $seal,
        'sealed_at'  => $seal ? mysql_to_rfc3339( $seal['sealed_at'] ) . 'Z' : null,
        'typed_name' => $seal ? (string) $seal['typed_name'] : '',
        'can_clear'  => $is_lead && $user_id > 0 && ! $is_bound,
      );
    }, $state['seats'] );
  }

  public function rest_terms_version( WP_REST_Request $request ) {
    $access = Xophz_Compass_Xp_Sprints_Access::require_role( (string) $request->get_param( 'id' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $version     = Xophz_Compass_Xp_Pacts_Terms::get_version( (string) $access['row']['id'], (int) $request->get_param( 'version' ) );
    $was_offered = $version && null !== $version['offered_at'];
    $is_visible  = $was_offered || ( $version && ( 'lead' === $access['role'] || 'observer' === $access['role'] || Xophz_Compass_Xp_Pacts_Seats::of_user( (string) $access['row']['id'], get_current_user_id() ) ) );
    return $is_visible
      ? rest_ensure_response( $version )
      : new WP_Error( 'version_not_found', 'That version of the terms was not found.', array( 'status' => 404 ) );
  }

  public function rest_save_terms( WP_REST_Request $request ) {
    $row    = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( (string) $request->get_param( 'id' ) );
    $action = $row && (int) $row['sealed_version'] > 0 ? 'propose_change' : 'edit_terms';
    $saved  = self::change( $request, $action, function ( array $row ) use ( $request ) {
      $terms = Xophz_Compass_Xp_Pacts_Terms::normalise( array( 'kit' => $row['kit'] ) + self::params( $request ), false );
      return is_wp_error( $terms ) ? $terms : Xophz_Compass_Xp_Pacts_Terms::save_draft( $row, get_current_user_id(), $terms );
    } );
    return is_wp_error( $saved ) ? $saved : self::terms_response( (string) $request->get_param( 'id' ) );
  }

  public function rest_offer( WP_REST_Request $request ) {
    $done = self::change_in_person( $request, 'offer', function ( array $row ) {
      return Xophz_Compass_Xp_Pacts_Terms::offer( $row, get_current_user_id() );
    } );
    return is_wp_error( $done ) ? $done : self::terms_response( (string) $request->get_param( 'id' ) );
  }

  public function rest_withdraw( WP_REST_Request $request ) {
    $done = self::change_in_person( $request, 'withdraw', function ( array $row ) {
      return Xophz_Compass_Xp_Pacts_Terms::withdraw( $row, get_current_user_id() );
    } );
    return is_wp_error( $done ) ? $done : self::terms_response( (string) $request->get_param( 'id' ) );
  }

  public function rest_seal( WP_REST_Request $request ) {
    $took_effect = false;
    $sealed      = self::change_in_person( $request, '', function ( array $row, array $state ) use ( $request, &$took_effect ) {
      $result      = Xophz_Compass_Xp_Pacts_Seals::seal( $row, $state, self::params( $request ) );
      $took_effect = ! is_wp_error( $result ) && $result['took_effect'];
      return $result;
    } );
    if ( is_wp_error( $sealed ) ) {
      return $sealed;
    }
    $sprint_id = (string) $request->get_param( 'id' );
    if ( $took_effect ) {
      $user_id = get_current_user_id();
      do_action( 'xophz_hog_sprint_signed', Xophz_Compass_Xp_Sprints_Store::hydrate_sprint( Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $sprint_id ), $user_id ), $user_id );
    }
    return self::terms_response( $sprint_id );
  }

  public function rest_decline( WP_REST_Request $request ) {
    $done = self::change_in_person( $request, 'decline', function ( array $row ) use ( $request ) {
      return Xophz_Compass_Xp_Pacts_Terms::decline( $row, get_current_user_id(), self::reason( $request ) );
    } );
    return is_wp_error( $done ) ? $done : self::terms_response( (string) $request->get_param( 'id' ) );
  }

  private static function reason( WP_REST_Request $request ): string {
    $reason = self::params( $request )['reason'] ?? '';
    return mb_substr( sanitize_textarea_field( is_scalar( $reason ) ? (string) $reason : '' ), 0, 500 );
  }

  /** Draft terms for a Sprint from before Pacts. It keeps running as it was until they are sealed. */
  public function rest_write_up( WP_REST_Request $request ) {
    $done = self::change( $request, 'write_it_up', function ( array $row ) {
      $terms = Xophz_Compass_Xp_Pacts_Terms::normalise( Xophz_Compass_Xp_Pacts_Terms::from_sprint( $row ), false );
      return is_wp_error( $terms ) ? $terms : self::start( (string) $row['id'], get_current_user_id(), $terms, $terms['seats'][0]['id'] );
    } );
    return is_wp_error( $done ) ? $done : self::terms_response( (string) $request->get_param( 'id' ) );
  }

  /** Version 1 and its seats. Runs inside Chronicle::transact. */
  public static function start( string $sprint_id, int $user_id, array $terms, string $seat_id ) {
    Xophz_Compass_Xp_Pacts_Terms::update_sprint( $sprint_id, array( 'kit' => $terms['kit'] ) );
    Xophz_Compass_Xp_Pacts_Terms::insert_version( $sprint_id, $user_id, $terms );
    Xophz_Compass_Xp_Pacts_Seats::sync( $sprint_id, null, $terms );
    return '' === $seat_id ? true : Xophz_Compass_Xp_Pacts_Seats::seat_user( $sprint_id, $seat_id, $user_id, $user_id );
  }

  public function rest_clear_seat( WP_REST_Request $request ) {
    $sprint_id = (string) $request->get_param( 'id' );
    $access    = Xophz_Compass_Xp_Sprints_Access::require_role( $sprint_id, array( 'lead' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    $done = Xophz_Compass_Xp_Pacts_Chronicle::transact( $sprint_id, function ( array $row ) use ( $request ) {
      return Xophz_Compass_Xp_Pacts_Seats::clear( $row, (string) $request->get_param( 'seat' ), get_current_user_id() );
    } );
    return is_wp_error( $done ) ? $done : self::terms_response( $sprint_id );
  }

  // ------------------------------------------------------ record and endings

  /** Every hand-in and every dispute. */
  public function rest_record( WP_REST_Request $request ) {
    $access = Xophz_Compass_Xp_Sprints_Access::require_role( (string) $request->get_param( 'id' ) );
    return is_wp_error( $access ) ? $access : self::record_response( $access['row'] );
  }

  private static function record_response( array $row ): WP_REST_Response {
    $user_id  = get_current_user_id();
    $can_act  = Xophz_Compass_Xp_Sprints_Access::is_party( $row, $user_id ) && ! Xophz_Compass_Xp_Pacts_Chronicle::is_finished( $row );
    return rest_ensure_response( array(
      'proofs'   => Xophz_Compass_Xp_Pacts_Proofs::list( (string) $row['id'] ),
      'disputes' => Xophz_Compass_Xp_Pacts_Disputes::list( (string) $row['id'], $user_id, $can_act ),
    ) );
  }

  public function rest_open_dispute( WP_REST_Request $request ) {
    return self::dispute( $request, function ( array $row ) use ( $request ) {
      return Xophz_Compass_Xp_Pacts_Disputes::open( (string) $row['id'], get_current_user_id(), self::params( $request ) );
    } );
  }

  public function rest_propose_dispute( WP_REST_Request $request ) {
    return self::act_on_dispute( $request, 'propose' );
  }

  public function rest_accept_dispute( WP_REST_Request $request ) {
    return self::act_on_dispute( $request, 'accept' );
  }

  public function rest_withdraw_dispute( WP_REST_Request $request ) {
    return self::act_on_dispute( $request, 'withdraw' );
  }

  private static function act_on_dispute( WP_REST_Request $request, string $action ) {
    return self::dispute( $request, function ( array $row ) use ( $request, $action ) {
      return Xophz_Compass_Xp_Pacts_Disputes::act( (string) $row['id'], (string) $request->get_param( 'did' ), get_current_user_id(), $action, self::params( $request ) );
    } );
  }

  private static function dispute( WP_REST_Request $request, callable $work ) {
    $done = self::change_in_person( $request, 'dispute', $work );
    return is_wp_error( $done ) ? $done : self::record_response( Xophz_Compass_Xp_Sprints_Store::get_sprint_row( (string) $request->get_param( 'id' ) ) );
  }

  public function rest_confirm_outcome( WP_REST_Request $request ) {
    return self::finish( $request, 'confirm_outcome', function ( array $row, array $state ) {
      return Xophz_Compass_Xp_Pacts_Lifecycle::confirm_outcome( $row, $state );
    } );
  }

  public function rest_close( WP_REST_Request $request ) {
    return self::finish( $request, 'close', function ( array $row ) {
      return Xophz_Compass_Xp_Pacts_Lifecycle::close( $row );
    } );
  }

  /** Leaving needs nobody's approval. People bound by the Pact are owed a reason; a draft is not. */
  public function rest_end( WP_REST_Request $request ) {
    $reason = self::reason( $request );
    return self::finish( $request, 'end', function ( array $row, array $state ) use ( $reason ) {
      return '' === $reason && Xophz_Compass_Xp_Pacts_Rules::is_sealed( $state )
        ? new WP_Error( 'missing_reason', 'Say why you are ending this Pact.', array( 'status' => 400 ) )
        : Xophz_Compass_Xp_Pacts_Lifecycle::end( $row, $reason );
    } );
  }

  private static function finish( WP_REST_Request $request, string $action, callable $work ) {
    $done = self::change_in_person( $request, $action, $work );
    return is_wp_error( $done ) ? $done : self::terms_response( (string) $request->get_param( 'id' ) );
  }

  // --------------------------------------------------------------- chronicle

  public function rest_chronicle( WP_REST_Request $request ) {
    $access = Xophz_Compass_Xp_Sprints_Access::require_role( (string) $request->get_param( 'id' ) );
    if ( is_wp_error( $access ) ) {
      return $access;
    }
    Xophz_Compass_Xp_Pacts_Chronicle::ensure_opened( $access['row'] );
    $events = Xophz_Compass_Xp_Pacts_Chronicle::list( (string) $access['row']['id'], max( 0, (int) $request->get_param( 'before' ) ), (int) ( $request->get_param( 'limit' ) ?: 50 ) );
    return rest_ensure_response( array( 'events' => $events ) );
  }

  public function rest_verify_chronicle( WP_REST_Request $request ) {
    $access = Xophz_Compass_Xp_Sprints_Access::require_role( (string) $request->get_param( 'id' ) );
    return is_wp_error( $access ) ? $access : rest_ensure_response( Xophz_Compass_Xp_Pacts_Chronicle::verify( (string) $access['row']['id'] ) );
  }
}
