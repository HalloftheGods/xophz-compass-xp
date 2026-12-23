<?php

/**
 * REST API endpoints for Realms and their Sprint blueprints under /xp/v1/realms and
 * /xp/v1/sprint-blueprints.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Sprints_Realms_Rest {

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
    $blueprints = Xophz_Compass_Xp_Sprints_Store::list_blueprints( $realm_id ? (string) $realm_id : null, get_current_user_id() );
    return rest_ensure_response( array( 'blueprints' => $blueprints ) );
  }

  public function rest_create_blueprint( WP_REST_Request $request ) {
    $params = $request->get_json_params() ?: $request->get_params();
    if ( empty( $params['realm_id'] ) ) {
      $realm              = Xophz_Compass_Xp_Sprints_Store::ensure_personal_realm( get_current_user_id() );
      $params['realm_id'] = $realm['id'];
    }
    $owned = Xophz_Compass_Xp_Sprints_Rest::require_owned_realm( (string) $params['realm_id'], get_current_user_id() );
    if ( is_wp_error( $owned ) ) {
      return $owned;
    }
    $bp = Xophz_Compass_Xp_Sprints_Store::create_blueprint( $params );
    return rest_ensure_response( $bp );
  }
}
