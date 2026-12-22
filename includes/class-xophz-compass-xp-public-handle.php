<?php
/**
 * Public member handles: user_nicename never carries an email address.
 *
 * WordPress builds user_nicename from user_login, so an account that signed up with an email
 * gets the address minus its punctuation as its public slug. New and updated accounts get a
 * neutral "member-xxxxxxxx" handle at write time. Accounts created before that, or on a site
 * without this plugin, have the slug blanked in REST output until `wp xp repair-handles`
 * replaces it. The stored slug is what get_user_by( 'slug' ) resolves, so lookups keep working.
 *
 * @package Xophz_Compass_Xp
 */

class Xophz_Compass_Xp_Public_Handle {

  const PREFIX        = 'member-';
  const PREVIOUS_META = '_xp_previous_nicename';
  const MAX_LENGTH    = 50;

  public $filter_hooks = array(
    'wp_pre_insert_user_data' => array( 'filter_insert_data', 10, 4 ),
    'rest_prepare_user'       => array( 'filter_rest_user', 10, 3 ),
  );

  public $action_hooks = array(
    'cli_init' => 'register_cli',
  );

  public function __construct( $plugin_name = '', $version = '' ) {}

  /** True when the account's slug is its email login or email address with punctuation removed. */
  public static function is_email_derived( $user ): bool {
    $slug = is_object( $user ) ? (string) ( $user->user_nicename ?? '' ) : '';
    if ( '' === $slug ) {
      return false;
    }
    foreach ( array( $user->user_login ?? '', $user->user_email ?? '' ) as $source ) {
      $source = (string) $source;
      if ( false !== strpos( $source, '@' ) && self::matches_source( $slug, $source ) ) {
        return true;
      }
    }
    return false;
  }

  /** Exact match, or core's collision form: the base cut to fit 50 characters plus "-N". */
  private static function matches_source( string $slug, string $source ): bool {
    $base = sanitize_title( mb_substr( $source, 0, self::MAX_LENGTH ) );
    if ( '' === $base ) {
      return false;
    }
    if ( $slug === $base ) {
      return true;
    }
    if ( 1 !== preg_match( '/^(.+)-(\d+)$/', $slug, $parts ) ) {
      return false;
    }
    $base_length = self::MAX_LENGTH - 1 - strlen( $parts[2] );
    return mb_substr( $base, 0, $base_length ) === $parts[1];
  }

  /** The slug that is safe to send to other members, or "" when it would reveal an email. */
  public static function for_user( $user ): string {
    if ( ! is_object( $user ) || self::is_email_derived( $user ) ) {
      return '';
    }
    return (string) ( $user->user_nicename ?? '' );
  }

  private static function generate(): string {
    do {
      $handle = self::PREFIX . strtolower( wp_generate_password( 8, false ) );
    } while ( get_user_by( 'slug', $handle ) );
    return $handle;
  }

  public function filter_insert_data( $data, $update = false, $user_id = null, $userdata = array() ) {
    if ( ! is_array( $data ) ) {
      return $data;
    }
    $login   = $data['user_login'] ?? ( is_array( $userdata ) ? ( $userdata['user_login'] ?? '' ) : '' );
    $account = (object) array(
      'user_login'    => $login,
      'user_email'    => $data['user_email'] ?? '',
      'user_nicename' => $data['user_nicename'] ?? '',
    );
    if ( self::is_email_derived( $account ) ) {
      $data['user_nicename'] = self::generate();
    }
    return $data;
  }

  /** Blanks slug and the author link (which contains it), except in the edit context. */
  public function filter_rest_user( $response, $user, $request ) {
    $can_rewrite = is_object( $response ) && method_exists( $response, 'get_data' ) && method_exists( $response, 'set_data' );
    $is_edit     = is_object( $request ) && method_exists( $request, 'get_param' ) && 'edit' === $request->get_param( 'context' );
    if ( ! $can_rewrite || $is_edit || ! self::is_email_derived( $user ) ) {
      return $response;
    }
    $data = $response->get_data();
    foreach ( array( 'slug', 'link' ) as $field ) {
      if ( is_array( $data ) && isset( $data[ $field ] ) ) {
        $data[ $field ] = '';
      }
    }
    $response->set_data( $data );
    return $response;
  }

  /**
   * Replaces email-derived slugs on existing accounts; the old one is kept in user meta.
   *
   * @return int[] IDs of the affected accounts.
   */
  public static function repair( bool $apply ): array {
    global $wpdb;
    $affected = array();
    $accounts = $wpdb->get_results( "SELECT ID, user_login, user_email, user_nicename FROM {$wpdb->users}" );
    foreach ( (array) $accounts as $account ) {
      if ( ! self::is_email_derived( $account ) ) {
        continue;
      }
      $user_id = (int) $account->ID;
      if ( $apply ) {
        $user = get_userdata( $user_id );
        update_user_meta( $user_id, self::PREVIOUS_META, $account->user_nicename );
        $updated = $wpdb->update( $wpdb->users, array( 'user_nicename' => self::generate() ), array( 'ID' => $user_id ) );
        if ( false === $updated ) {
          continue;
        }
        clean_user_cache( $user );
      }
      $affected[] = $user_id;
    }
    return $affected;
  }

  public function register_cli() {
    WP_CLI::add_command( 'xp repair-handles', array( __CLASS__, 'cli_repair' ) );
  }

  /**
   * Replace public slugs that were built from an email address.
   *
   * ## OPTIONS
   *
   * [--apply]
   * : Write the changes. Without it, only the affected user IDs are listed.
   */
  public static function cli_repair( $args, $assoc_args ) {
    $apply = ! empty( $assoc_args['apply'] );
    $ids   = self::repair( $apply );
    WP_CLI::log( 'User IDs: ' . ( $ids ? implode( ', ', $ids ) : 'none' ) );
    WP_CLI::success( sprintf( $apply ? '%d handles replaced.' : '%d handles need replacing (dry run).', count( $ids ) ) );
  }
}
