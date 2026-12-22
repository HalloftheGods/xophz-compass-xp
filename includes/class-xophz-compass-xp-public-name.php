<?php
/**
 * Public member names: an email address is never sent out as someone's name.
 *
 * WordPress sets display_name (and often nickname and user_login) to the email address for
 * accounts that signed up with one. Any name the Hall shows to other members goes through
 * for_user(), which skips email-shaped candidates and falls back to the generic "Member".
 * The REST filters apply the same rule to core wp/v2/users `name` and wp/v2/comments
 * `author_name`, except in the edit context, which already requires edit rights.
 *
 * @package Xophz_Compass_Xp
 */

class Xophz_Compass_Xp_Public_Name {

  const FALLBACK = 'Member';

  public $filter_hooks = array(
    'rest_prepare_user'    => array( 'filter_rest_user', 10, 3 ),
    'rest_prepare_comment' => array( 'filter_rest_comment', 10, 3 ),
  );

  public function __construct( $plugin_name = '', $version = '' ) {}

  /** True when the text holds anything shaped like local@domain. */
  public static function is_email_like( string $value ): bool {
    return 1 === preg_match( '/[^\s@]+@[^\s@]+/', $value );
  }

  /** The first non-empty, non-email candidate, or "Member". */
  public static function pick( array $candidates ): string {
    foreach ( $candidates as $candidate ) {
      $name = trim( (string) $candidate );
      if ( '' !== $name && ! self::is_email_like( $name ) ) {
        return $name;
      }
    }
    return self::FALLBACK;
  }

  /** Display name, then nickname, then user_login, skipping any that look like an email. */
  public static function for_user( $user ): string {
    if ( ! is_object( $user ) ) {
      return self::FALLBACK;
    }
    $user_id  = (int) ( $user->ID ?? 0 );
    $nickname = ( $user_id > 0 && function_exists( 'get_user_meta' ) )
      ? (string) get_user_meta( $user_id, 'nickname', true )
      : '';
    return self::pick( array( $user->display_name ?? '', $nickname, $user->user_login ?? '' ) );
  }

  public function filter_rest_user( $response, $user, $request ) {
    return self::mask_field( $response, $request, 'name', $user );
  }

  public function filter_rest_comment( $response, $comment, $request ) {
    $author_id = is_object( $comment ) ? (int) ( $comment->user_id ?? 0 ) : 0;
    $author    = ( $author_id > 0 && function_exists( 'get_userdata' ) ) ? get_userdata( $author_id ) : null;
    return self::mask_field( $response, $request, 'author_name', $author );
  }

  private static function mask_field( $response, $request, string $field, $user ) {
    $can_rewrite = is_object( $response ) && method_exists( $response, 'get_data' ) && method_exists( $response, 'set_data' );
    if ( ! $can_rewrite ) {
      return $response;
    }
    $is_edit = is_object( $request ) && method_exists( $request, 'get_param' ) && 'edit' === $request->get_param( 'context' );
    $data    = $response->get_data();
    $value   = is_array( $data ) && isset( $data[ $field ] ) && is_string( $data[ $field ] ) ? $data[ $field ] : '';
    if ( $is_edit || ! self::is_email_like( $value ) ) {
      return $response;
    }
    $data[ $field ] = self::for_user( $user );
    $response->set_data( $data );
    return $response;
  }
}
