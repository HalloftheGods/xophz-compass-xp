<?php

/**
 * Turnkey multi-vertical gamification blueprints installer and REST controller.
 *
 * Installs idempotent starters (Actions, Badges, Goals, Shop Rewards, AP Perks)
 * from Xophz_Compass_Xp_Blueprint_Catalog.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/automation
 */

class Xophz_Compass_Xp_Blueprints {

  const REST_NAMESPACE = 'xp/v1';

  private $plugin_name;
  private $version;

  public $action_hooks = [
    'rest_api_init' => [ 'register_routes', 10 ],
  ];

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public function register_routes(): void {
    $manage = [ $this, 'can_manage' ];

    register_rest_route( self::REST_NAMESPACE, '/blueprints', [
      'methods'             => 'GET',
      'callback'            => [ $this, 'rest_list' ],
      'permission_callback' => $manage,
    ] );

    register_rest_route( self::REST_NAMESPACE, '/blueprints/(?P<slug>[a-z0-9_-]+)/install', [
      'methods'             => 'POST',
      'callback'            => [ $this, 'rest_install' ],
      'permission_callback' => $manage,
    ] );
  }

  public function can_manage(): bool {
    return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
  }

  public function rest_list() {
    return rest_ensure_response( [ 'success' => true, 'items' => self::list_blueprints() ] );
  }

  public function rest_install( $request ) {
    $slug = sanitize_key( (string) $request->get_param( 'slug' ) );
    return rest_ensure_response( self::install_blueprint( $slug ) );
  }

  /**
   * Summary metadata for all starter verticals.
   */
  public static function list_blueprints(): array {
    $out = [];
    foreach ( Xophz_Compass_Xp_Blueprint_Catalog::definitions() as $slug => $def ) {
      $out[] = [
        'slug'        => $slug,
        'title'       => $def['title'],
        'category'    => $def['category'],
        'icon'        => $def['icon'],
        'color'       => $def['color'],
        'description' => $def['description'],
        'highlights'  => $def['highlights'],
        'counts'      => [
          'actions' => count( $def['actions'] ),
          'badges'  => count( $def['badges'] ),
          'goals'   => count( $def['goals'] ),
          'rewards' => count( $def['rewards'] ),
          'perks'   => count( $def['perks'] ),
        ],
      ];
    }
    return $out;
  }

  /**
   * Idempotently install actions, badges, rewards, perks, and goals for a vertical.
   */
  public static function install_blueprint( string $slug ): array {
    $defs = Xophz_Compass_Xp_Blueprint_Catalog::definitions();
    if ( ! isset( $defs[ $slug ] ) ) {
      return [ 'success' => false, 'reason' => 'blueprint_not_found' ];
    }
    $def        = $defs[ $slug ];
    $action_ids = [];
    foreach ( $def['actions'] as $action ) {
      $action_ids[] = self::upsert_action( $action );
    }

    $badge_map = [];
    foreach ( $def['badges'] as $badge ) {
      $bid                             = self::upsert_badge( $badge );
      $badge_map[ (string) $badge['ref'] ] = $bid;
    }

    $reward_ids = [];
    foreach ( $def['rewards'] as $reward ) {
      $reward_ids[] = self::upsert_reward( $reward );
    }

    $perk_ids = [];
    foreach ( $def['perks'] as $perk ) {
      $perk_ids[] = self::upsert_perk( $perk );
    }

    $goal_map = [];
    $goal_ids = [];
    foreach ( $def['goals'] as $goal ) {
      $gid                            = self::upsert_goal( $goal, $badge_map, $goal_map );
      $goal_map[ (string) $goal['ref'] ] = $gid;
      $goal_ids[]                     = $gid;
    }

    return [
      'success'   => true,
      'slug'      => $slug,
      'installed' => [
        'actions' => $action_ids,
        'badges'  => array_values( $badge_map ),
        'goals'   => $goal_ids,
        'rewards' => $reward_ids,
        'perks'   => $perk_ids,
      ],
    ];
  }

  private static function find_post_by_title( string $post_type, string $title ): int {
    $posts = get_posts( [ 'post_type' => $post_type, 'posts_per_page' => -1, 'post_status' => [ 'publish', 'draft' ] ] );
    if ( ! is_array( $posts ) ) {
      return 0;
    }
    $needle = strtolower( trim( $title ) );
    foreach ( $posts as $post ) {
      if ( strtolower( trim( (string) $post->post_title ) ) === $needle ) {
        return (int) $post->ID;
      }
    }
    return 0;
  }

  private static function upsert_action( array $action ): int {
    $slug  = Xophz_Compass_Xp_System_Actions::sanitize_slug( (string) $action['action_slug'] );
    $posts = get_posts( [ 'post_type' => 'xp_action', 'posts_per_page' => -1, 'post_status' => [ 'publish', 'draft' ] ] );
    $existing_id = 0;
    if ( is_array( $posts ) ) {
      foreach ( $posts as $post ) {
        if ( (string) get_post_meta( $post->ID, '_xp_action_slug', true ) === $slug ) {
          $existing_id = (int) $post->ID;
          break;
        }
      }
    }
    $data = [
      'post_title'  => (string) $action['title'],
      'post_status' => 'publish',
      'post_type'   => 'xp_action',
      'post_name'   => $slug,
    ];
    if ( $existing_id > 0 ) {
      $data['ID'] = $existing_id;
      $post_id    = (int) wp_update_post( $data );
    } else {
      $post_id = (int) wp_insert_post( $data );
      update_post_meta( $post_id, '_xp_action_token', bin2hex( random_bytes( 16 ) ) );
    }
    update_post_meta( $post_id, '_xp_action_slug', $slug );
    update_post_meta( $post_id, '_xp_action_icon', (string) ( $action['icon'] ?? 'fas fa-bolt' ) );
    update_post_meta( $post_id, '_xp_data_schema', wp_json_encode( $action['data_schema'] ?? [] ) );
    return $post_id;
  }

  private static function upsert_badge( array $badge ): int {
    $id  = self::find_post_by_title( 'xp_badge', (string) $badge['title'] );
    $res = Xophz_Compass_Xp_Catalog_Rest::save_badge( $badge, $id );
    return (int) ( $res['item']['id'] ?? $id );
  }

  private static function upsert_reward( array $reward ): int {
    $id  = self::find_post_by_title( 'xp_accessory', (string) $reward['title'] );
    $res = Xophz_Compass_Xp_Catalog_Rest::save_reward( $reward, $id );
    return (int) ( $res['item']['id'] ?? $id );
  }

  private static function upsert_perk( array $perk ): int {
    $id  = self::find_post_by_title( 'xp_ability', (string) $perk['title'] );
    $res = Xophz_Compass_Xp_Catalog_Rest::save_perk( $perk, $id );
    return (int) ( $res['item']['id'] ?? $id );
  }

  private static function upsert_goal( array $goal, array $badge_map, array $goal_map ): int {
    $id     = self::find_post_by_title( 'xp_goal', (string) $goal['title'] );
    $config = $goal['config'];

    foreach ( $config['requirements'] as $idx => $req ) {
      if ( ! empty( $req['goal_refs'] ) && is_array( $req['goal_refs'] ) ) {
        $resolved = [];
        foreach ( $req['goal_refs'] as $ref ) {
          if ( isset( $goal_map[ $ref ] ) ) {
            $resolved[] = $goal_map[ $ref ];
          }
        }
        $config['requirements'][ $idx ]['target_goals'] = $resolved;
        unset( $config['requirements'][ $idx ]['goal_refs'] );
      }
    }

    foreach ( $config['outcomes'] as $idx => $out ) {
      if ( ! empty( $out['badge_ref'] ) && isset( $badge_map[ $out['badge_ref'] ] ) ) {
        $config['outcomes'][ $idx ]['badge_id'] = $badge_map[ $out['badge_ref'] ];
        unset( $config['outcomes'][ $idx ]['badge_ref'] );
      }
    }

    $data = [
      'post_title'  => (string) $goal['title'],
      'post_status' => 'publish',
      'post_type'   => 'xp_goal',
    ];
    if ( $id > 0 ) {
      $data['ID'] = $id;
      $post_id    = (int) wp_update_post( $data );
    } else {
      $post_id = (int) wp_insert_post( $data );
    }
    update_post_meta( $post_id, '_goal_config', wp_json_encode( $config ) );
    return $post_id;
  }
}
