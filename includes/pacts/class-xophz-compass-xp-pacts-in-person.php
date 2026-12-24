<?php

/**
 * Tells a person using the Hall from something acting for them. Agreeing is only ever done in person:
 * not by an API key, an application password, or an assistant such as North, which works inside the
 * person's own session by calling one route from within another.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_In_Person {

  /** How many REST routes are running inside each other. 1 is the request that was sent. */
  private static $depth = 0;

  private $plugin_name;
  private $version;

  public $filter_hooks = array(
    'rest_request_before_callbacks' => array( 'enter', 1, 1 ),
    'rest_request_after_callbacks'  => array( 'leave', 999, 1 ),
  );

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public function enter( $response ) {
    self::$depth++;
    return $response;
  }

  public function leave( $response ) {
    self::$depth--;
    return $response;
  }

  /** Null when the person sent this request themselves. */
  public static function refusal( WP_REST_Request $request ): ?WP_Error {
    $is_theirs = self::$depth <= 1
      && ! Xophz_Compass_Xp_Key_Scopes::is_key_request( $request )
      && null === rest_get_authenticated_app_password();
    return $is_theirs ? null : new WP_Error( 'key_session_required', 'Sign in to the Hall to do this yourself.', array( 'status' => 403 ) );
  }
}
