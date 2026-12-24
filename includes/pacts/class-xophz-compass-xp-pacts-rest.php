<?php

/**
 * REST API endpoints for Pacts under /xp/v1/sprints/{id}.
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
