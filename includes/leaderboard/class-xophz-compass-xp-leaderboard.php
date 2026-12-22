<?php
/**
 * Public Counter-Strike style leaderboard, player stat sheet, and head-to-head compare API.
 *
 * Routes:
 *   GET /xp/v1/leaderboard?metric=total_xp|shipped|streak|parties|replies&limit=25&scope=site|network
 *   GET /xp/v1/players/{id}
 *   GET /xp/v1/compare?a={id}&b={id}
 */
class Xophz_Compass_Xp_Leaderboard {
  private $plugin_name;
  private $version;

  public $action_hooks = array(
    'rest_api_init' => 'register_routes',
  );

  const ALLOWED_METRICS = array( 'total_xp', 'shipped', 'streak', 'parties', 'replies' );
  const MAX_LIMIT       = 100;
  const DEFAULT_LIMIT   = 25;

  public function __construct( $plugin_name, $version ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public function register_routes() {
    register_rest_route( 'xp/v1', '/leaderboard', array(
      'methods'             => 'GET',
      'callback'            => array( $this, 'rest_get_leaderboard' ),
      'permission_callback' => 'is_user_logged_in',
      'args'                => array(
        'metric' => array(
          'type'    => 'string',
          'default' => 'total_xp',
          'enum'    => self::ALLOWED_METRICS,
        ),
        'limit'  => array(
          'type'    => 'integer',
          'default' => self::DEFAULT_LIMIT,
        ),
        'scope'  => array(
          'type'    => 'string',
          'default' => 'site',
          'enum'    => array( 'site', 'network' ),
        ),
      ),
    ) );

    register_rest_route( 'xp/v1', '/players/(?P<id>\d+)', array(
      'methods'             => 'GET',
      'callback'            => array( $this, 'rest_get_player' ),
      'permission_callback' => 'is_user_logged_in',
    ) );

    register_rest_route( 'xp/v1', '/compare', array(
      'methods'             => 'GET',
      'callback'            => array( $this, 'rest_compare_players' ),
      'permission_callback' => 'is_user_logged_in',
      'args'                => array(
        'a' => array( 'required' => true, 'type' => 'integer' ),
        'b' => array( 'required' => true, 'type' => 'integer' ),
      ),
    ) );
  }

  public function rest_get_leaderboard( WP_REST_Request $request ) {
    $metric = (string) $request->get_param( 'metric' );
    $scope  = (string) $request->get_param( 'scope' );
    $limit  = max( 1, min( self::MAX_LIMIT, (int) $request->get_param( 'limit' ) ) );

    $all     = self::build_roster( $scope );
    $ranked  = self::rank_roster( $all, $metric );
    $sliced  = array_slice( $ranked, 0, $limit );

    return rest_ensure_response( array(
      'metric'      => $metric,
      'scope'       => $scope,
      'total_count' => count( $ranked ),
      'entries'     => $sliced,
    ) );
  }

  public function rest_get_player( WP_REST_Request $request ) {
    $user_id = (int) $request->get_param( 'id' );
    $user    = get_userdata( $user_id );
    if ( ! $user ) {
      return new WP_Error( 'player_not_found', 'Player not found.', array( 'status' => 404 ) );
    }

    $roster = self::rank_roster( self::build_roster( 'site' ), 'total_xp' );
    $entry  = self::find_in_roster( $roster, $user_id );
    if ( ! $entry ) {
      $entry = self::build_player_entry( $user, 'site' );
      $entry['rank']       = count( $roster ) + 1;
      $entry['percentile'] = 0;
    }

    $entry['badges'] = self::public_badges( $user_id );
    return rest_ensure_response( $entry );
  }

  public function rest_compare_players( WP_REST_Request $request ) {
    $a_id = (int) $request->get_param( 'a' );
    $b_id = (int) $request->get_param( 'b' );
    $user_a = get_userdata( $a_id );
    $user_b = get_userdata( $b_id );

    if ( ! $user_a || ! $user_b ) {
      return new WP_Error( 'player_not_found', 'One or both players were not found.', array( 'status' => 404 ) );
    }

    $roster  = self::rank_roster( self::build_roster( 'site' ), 'total_xp' );
    $entry_a = self::find_in_roster( $roster, $a_id ) ?: self::build_player_entry( $user_a, 'site' );
    $entry_b = self::find_in_roster( $roster, $b_id ) ?: self::build_player_entry( $user_b, 'site' );

    return rest_ensure_response( array(
      'a'      => $entry_a,
      'b'      => $entry_b,
      'deltas' => self::compute_deltas( $entry_a, $entry_b ),
    ) );
  }

  /**
   * Computes normalized 0-100 radar scores across 5 builder axes.
   */
  public static function compute_radar( array $stats, int $badges_count, int $topics_count, int $replies_count ): array {
    $shipped   = (int) ( $stats['shipped'] ?? 0 );
    $checkins  = (int) ( $stats['checkins'] ?? 0 );
    $streak    = (int) ( $stats['streak'] ?? 0 );
    $parties   = (int) ( $stats['parties_joined'] ?? 0 ) + (int) ( $stats['parties_created'] ?? 0 );
    $endorse   = (int) ( $stats['endorsements'] ?? 0 );

    return array(
      'shipping'    => min( 100, $shipped * 20 ),
      'reliability' => min( 100, ( $streak * 15 ) + ( $checkins * 5 ) ),
      'teamwork'    => min( 100, $parties * 25 ),
      'influence'   => min( 100, ( $topics_count * 12 ) + ( $replies_count * 6 ) + ( $endorse * 15 ) ),
      'craft'       => min( 100, $badges_count * 20 ),
    );
  }

  /**
   * Builds ranked roster sorted by requested metric with rank and percentile.
   */
  public static function rank_roster( array $entries, string $metric ): array {
    usort( $entries, function ( array $left, array $right ) use ( $metric ): int {
      $val_l = self::metric_value( $left, $metric );
      $val_r = self::metric_value( $right, $metric );
      if ( $val_l !== $val_r ) {
        return $val_r <=> $val_l;
      }
      return ( $right['total_xp'] ?? 0 ) <=> ( $left['total_xp'] ?? 0 );
    } );

    $total = count( $entries );
    foreach ( $entries as $index => &$entry ) {
      $entry['rank']       = $index + 1;
      $entry['percentile'] = $total <= 1
        ? 100
        : (int) round( ( ( $total - 1 - $index ) / ( $total - 1 ) ) * 100 );
    }
    unset( $entry );

    return $entries;
  }

  public static function compute_deltas( array $a, array $b ): array {
    return array(
      'total_xp' => (int) $a['total_xp'] - (int) $b['total_xp'],
      'level'    => (int) $a['level'] - (int) $b['level'],
      'shipped'  => (int) ( $a['stats']['shipped'] ?? 0 ) - (int) ( $b['stats']['shipped'] ?? 0 ),
      'streak'   => (int) ( $a['stats']['streak'] ?? 0 ) - (int) ( $b['stats']['streak'] ?? 0 ),
      'parties'  => self::metric_value( $a, 'parties' ) - self::metric_value( $b, 'parties' ),
    );
  }

  private static function metric_value( array $entry, string $metric ): int {
    $stats = is_array( $entry['stats'] ?? null ) ? $entry['stats'] : array();
    switch ( $metric ) {
      case 'shipped':
        return (int) ( $stats['shipped'] ?? 0 );
      case 'streak':
        return (int) ( $stats['streak'] ?? 0 );
      case 'parties':
        return (int) ( $stats['parties_joined'] ?? 0 ) + (int) ( $stats['parties_created'] ?? 0 );
      case 'replies':
        return (int) ( $entry['replies_count'] ?? 0 );
      case 'total_xp':
      default:
        return (int) ( $entry['total_xp'] ?? 0 );
    }
  }

  private static function build_roster( string $scope ): array {
    $blog_id = 'network' === $scope ? 0 : get_current_blog_id();
    $users   = get_users( array(
      'blog_id' => $blog_id,
      'number'  => 200,
      'fields'  => 'all',
    ) );

    $entries = array();
    foreach ( $users as $user ) {
      $entries[] = self::build_player_entry( $user, $scope );
    }
    return $entries;
  }

  private static function build_player_entry( WP_User $user, string $scope ): array {
    $user_id   = (int) $user->ID;
    $xp_state  = Xophz_Compass_Xp_Players::get_user_stats( $user_id );
    $total_xp  = (int) ( $xp_state['total_xp'] ?? 0 );
    $level     = (int) ( $xp_state['level'] ?? 1 );

    if ( 'network' === $scope ) {
      $net      = Xophz_Compass_Xp_Players::get_user_network_stats( $user_id );
      $total_xp = (int) ( $net['total_xp'] ?? $total_xp );
      $level    = Xophz_Compass_Xp_Players::calculate_level( $total_xp );
    }

    $raw_stats = is_object( $xp_state['stats'] ?? null )
      ? (array) $xp_state['stats']
      : ( is_array( $xp_state['stats'] ?? null ) ? $xp_state['stats'] : array() );

    $stats = array(
      'shipped'         => (int) ( $raw_stats['shipped'] ?? 0 ),
      'checkins'        => (int) ( $raw_stats['checkins'] ?? 0 ),
      'streak'          => (int) ( $raw_stats['streak'] ?? 0 ),
      'parties_joined'  => (int) ( $raw_stats['parties_joined'] ?? 0 ),
      'parties_created' => (int) ( $raw_stats['parties_created'] ?? 0 ),
      'endorsements'    => (int) ( $raw_stats['endorsements'] ?? 0 ),
    );

    $badges        = self::public_badges( $user_id );
    $badges_count  = count( $badges );
    $topics_count  = (int) count_user_posts( $user_id, 'cafeteria_topic', true );
    $replies_count = (int) get_comments( array( 'user_id' => $user_id, 'count' => true, 'status' => 'approve' ) );
    $class_title   = (string) get_user_meta( $user_id, '_hall_character_class', true );

    return array(
      'user_id'         => $user_id,
      'slug'            => Xophz_Compass_Xp_Public_Handle::for_user( $user ),
      'display_name'    => Xophz_Compass_Xp_Public_Name::for_user( $user ),
      'avatar'          => (string) get_avatar_url( $user_id, array( 'size' => 96 ) ),
      'level'           => $level,
      'total_xp'        => $total_xp,
      'title'           => $class_title ? $class_title : (string) ( $xp_state['title'] ?? 'Hall Member' ),
      'character_class' => $class_title,
      'badges_count'    => $badges_count,
      'topics_count'    => $topics_count,
      'replies_count'   => $replies_count,
      'stats'           => $stats,
      'radar'           => self::compute_radar( $stats, $badges_count, $topics_count, $replies_count ),
    );
  }

  private static function public_badges( int $user_id ): array {
    $unlocked = json_decode( (string) get_user_meta( $user_id, '_xp_unlocked_badges', true ), true );
    if ( ! is_array( $unlocked ) || empty( $unlocked ) ) {
      return array();
    }

    $badges = array();
    foreach ( array_map( 'intval', $unlocked ) as $badge_id ) {
      $post = get_post( $badge_id );
      $is_valid = $post && 'xp_badge' === $post->post_type && 'publish' === $post->post_status;
      if ( ! $is_valid ) {
        continue;
      }
      $badges[] = array(
        'id'    => (string) $badge_id,
        'label' => (string) $post->post_title,
      );
    }
    return $badges;
  }

  private static function find_in_roster( array $roster, int $user_id ): ?array {
    foreach ( $roster as $entry ) {
      if ( (int) $entry['user_id'] === $user_id ) {
        return $entry;
      }
    }
    return null;
  }
}
