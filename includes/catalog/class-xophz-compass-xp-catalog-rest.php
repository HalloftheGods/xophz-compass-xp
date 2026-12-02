<?php

/**
 * Unified REST CRUD controller for the XP Gamification OS catalog and members.
 *
 * Backs Tasks (xp_achievement), Reward Shop items (xp_accessory), Perks/Abilities
 * (xp_ability), Milestone Badges (xp_badge), Overview KPIs, and audited member
 * ledger adjustments under /wp-json/xp/v1/.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/catalog
 */

class Xophz_Compass_Xp_Catalog_Rest {

  const REST_NAMESPACE = 'xp/v1';

  private $plugin_name;
  private $version;

  public $action_hooks = [
    'rest_api_init' => [ 'register_rest_routes', 10 ],
  ];

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public function register_rest_routes(): void {
    $manage = [ $this, 'can_manage_catalog' ];
    $signed = [ $this, 'is_logged_in' ];

    register_rest_route( self::REST_NAMESPACE, '/catalog/overview', [
      'methods'             => 'GET',
      'callback'            => [ $this, 'rest_get_overview' ],
      'permission_callback' => $signed,
    ] );

    $this->register_crud( 'tasks', 'task', $signed, $manage );
    register_rest_route( self::REST_NAMESPACE, '/catalog/tasks/(?P<id>\d+)/complete', [
      'methods'             => 'POST',
      'callback'            => [ $this, 'rest_complete_task' ],
      'permission_callback' => $signed,
    ] );

    $this->register_crud( 'rewards', 'reward', $signed, $manage );
    register_rest_route( self::REST_NAMESPACE, '/catalog/rewards/(?P<id>\d+)/redeem', [
      'methods'             => 'POST',
      'callback'            => [ $this, 'rest_redeem_reward' ],
      'permission_callback' => $signed,
    ] );

    $this->register_crud( 'perks', 'perk', $signed, $manage );
    $this->register_crud( 'badges', 'badge', $signed, $manage );

    register_rest_route( self::REST_NAMESPACE, '/catalog/badges/(?P<id>\d+)/grant', [
      'methods'             => 'POST',
      'callback'            => [ $this, 'rest_grant_badge' ],
      'permission_callback' => $manage,
    ] );

    register_rest_route( self::REST_NAMESPACE, '/members', [
      'methods'             => 'GET',
      'callback'            => [ $this, 'rest_list_members' ],
      'permission_callback' => $signed,
    ] );

    register_rest_route( self::REST_NAMESPACE, '/members/(?P<id>\d+)/adjust', [
      'methods'             => 'POST',
      'callback'            => [ $this, 'rest_adjust_member' ],
      'permission_callback' => $manage,
    ] );
  }

  private function register_crud( string $plural, string $singular, callable $read_cb, callable $write_cb ): void {
    register_rest_route( self::REST_NAMESPACE, "/catalog/{$plural}", [
      [ 'methods' => 'GET',  'callback' => [ $this, "rest_list_{$plural}" ],   'permission_callback' => $read_cb ],
      [ 'methods' => 'POST', 'callback' => [ $this, "rest_save_{$singular}" ], 'permission_callback' => $write_cb ],
    ] );
    register_rest_route( self::REST_NAMESPACE, "/catalog/{$plural}/(?P<id>\d+)", [
      [ 'methods' => [ 'PUT', 'POST' ], 'callback' => [ $this, "rest_save_{$singular}" ],   'permission_callback' => $write_cb ],
      [ 'methods' => 'DELETE',          'callback' => [ $this, "rest_delete_{$singular}" ], 'permission_callback' => $write_cb ],
    ] );
  }

  public function can_manage_catalog(): bool {
    return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
  }

  public function is_logged_in(): bool {
    return (int) get_current_user_id() > 0;
  }

  public function rest_get_overview() {
    $tasks   = self::list_tasks();
    $rewards = self::list_rewards();
    $perks   = self::list_perks();
    $badges  = self::list_badges();
    $members = self::list_members( '', 50 );

    $total_gp = 0;
    foreach ( $members as $m ) {
      $total_gp += max( 0, (int) $m['total_gp'] );
    }

    $commerce = Xophz_Compass_Xp_Settings::get_commerce_settings();

    return rest_ensure_response( [
      'success' => true,
      'counts'  => [
        'tasks'   => count( $tasks ),
        'rewards' => count( $rewards ),
        'perks'   => count( $perks ),
        'badges'  => count( $badges ),
        'members' => count( $members ),
      ],
      'economy' => [
        'total_gp_circulating' => $total_gp,
        'gp_value_minor'       => Xophz_Compass_Xp_Commerce_Math::gp_to_credit_minor( $total_gp, $commerce ),
        'base_cashback_percent'=> (float) $commerce['base_cashback_percent'],
        'gp_per_dollar_credit' => Xophz_Compass_Xp_Commerce_Math::gp_per_dollar_credit( $commerce ),
      ],
      'top_members' => array_slice( $members, 0, 5 ),
    ] );
  }

  // --- TASKS (xp_achievement) ---

  public function rest_list_tasks() {
    return rest_ensure_response( [ 'success' => true, 'items' => self::list_tasks() ] );
  }

  public function rest_save_task( $request ) {
    $id     = (int) $request->get_param( 'id' );
    $params = $this->read_json( $request );
    $saved  = self::save_task( $params, $id );
    return rest_ensure_response( $saved );
  }

  public function rest_delete_task( $request ) {
    return rest_ensure_response( self::delete_post_item( (int) $request->get_param( 'id' ), 'xp_achievement' ) );
  }

  public function rest_complete_task( $request ) {
    $task_id   = (int) $request->get_param( 'id' );
    $params    = $this->read_json( $request );
    $target_id = $this->resolve_target_user( $params );
    return rest_ensure_response( self::complete_task( $task_id, $target_id ) );
  }

  public static function list_tasks(): array {
    $posts = get_posts( [ 'post_type' => 'xp_achievement', 'posts_per_page' => -1, 'post_status' => [ 'publish', 'draft' ], 'orderby' => 'date', 'order' => 'DESC' ] );
    return array_map( [ self::class, 'hydrate_task' ], is_array( $posts ) ? $posts : [] );
  }

  public static function save_task( array $raw, int $id = 0 ): array {
    $clean = Xophz_Compass_Xp_Catalog_Rules::sanitize_task( $raw );
    if ( '' === $clean['title'] ) {
      return [ 'success' => false, 'reason' => 'title_required' ];
    }
    $post_id = self::upsert_post( 'xp_achievement', $clean['title'], $clean['description'], $clean['active'], $id );
    if ( $post_id <= 0 ) {
      return [ 'success' => false, 'reason' => 'save_failed' ];
    }
    update_post_meta( $post_id, '_xp_achievement_xp', $clean['xp'] );
    update_post_meta( $post_id, '_xp_achievement_gp', $clean['gp'] );
    update_post_meta( $post_id, '_xp_achievement_ap', $clean['ap'] );
    update_post_meta( $post_id, '_xp_achievement_custom_rewards', wp_json_encode( $clean['custom_rewards'] ) );
    update_post_meta( $post_id, '_xp_achievement_repeat_every', $clean['repeat_every'] );
    update_post_meta( $post_id, '_xp_achievement_repeat_count', $clean['repeat_count'] );
    update_post_meta( $post_id, '_xp_achievement_category', $clean['category'] );
    update_post_meta( $post_id, '_xp_achievement_icon', $clean['icon'] );

    return [ 'success' => true, 'item' => self::hydrate_task( get_post( $post_id ) ) ];
  }

  public static function complete_task( int $task_id, int $user_id ): array {
    if ( $task_id <= 0 || $user_id <= 0 ) {
      return [ 'success' => false, 'reason' => 'invalid_args' ];
    }
    $post = get_post( $task_id );
    if ( ! is_object( $post ) || 'xp_achievement' !== (string) $post->post_type ) {
      return [ 'success' => false, 'reason' => 'task_not_found' ];
    }
    $task = self::hydrate_task( $post );
    $key  = 'task_complete:' . $task_id . ':' . $user_id . ':' . uniqid( '', true );

    $res = Xophz_Compass_Xp_Ledger::record( [
      'user_id'         => $user_id,
      'source_type'     => 'task',
      'source_id'       => "xp_task:{$task_id}",
      'idempotency_key' => $key,
      'xp_delta'        => (int) $task['xp'],
      'ap_delta'        => (int) $task['ap'],
      'gp_delta'        => (int) $task['gp'],
      'meta'            => [ 'task_id' => $task_id, 'title' => $task['title'] ],
    ] );

    if ( ! empty( $task['custom_rewards'] ) && class_exists( 'Xophz_Compass_Xp_Players' ) ) {
      foreach ( $task['custom_rewards'] as $slug => $delta ) {
        Xophz_Compass_Xp_Players::modify_stat( $user_id, (string) $slug, (int) $delta );
      }
    }

    do_action( 'xp_task_completed', $task_id, $user_id, $task );
    do_action( 'xophz_compass_record_action', 'task_completed', $user_id, [
      'task_id'  => $task_id,
      'title'    => (string) $task['title'],
      'category' => (string) $task['category'],
      'task_xp'  => (int) $task['xp'],
      'task_gp'  => (int) $task['gp'],
      'task_ap'  => (int) $task['ap'],
    ] );

    return [ 'success' => true, 'task' => $task, 'ledger' => $res ];
  }

  // --- REWARD SHOP (xp_accessory) ---

  public function rest_list_rewards() {
    return rest_ensure_response( [ 'success' => true, 'items' => self::list_rewards() ] );
  }

  public function rest_save_reward( $request ) {
    return rest_ensure_response( self::save_reward( $this->read_json( $request ), (int) $request->get_param( 'id' ) ) );
  }

  public function rest_delete_reward( $request ) {
    return rest_ensure_response( self::delete_post_item( (int) $request->get_param( 'id' ), 'xp_accessory' ) );
  }

  public function rest_redeem_reward( $request ) {
    $reward_id = (int) $request->get_param( 'id' );
    $target_id = $this->resolve_target_user( $this->read_json( $request ) );
    return rest_ensure_response( self::redeem_reward( $reward_id, $target_id ) );
  }

  public static function list_rewards(): array {
    $posts = get_posts( [ 'post_type' => 'xp_accessory', 'posts_per_page' => -1, 'post_status' => [ 'publish', 'draft' ], 'orderby' => 'date', 'order' => 'DESC' ] );
    return array_map( [ self::class, 'hydrate_reward' ], is_array( $posts ) ? $posts : [] );
  }

  public static function save_reward( array $raw, int $id = 0 ): array {
    $clean = Xophz_Compass_Xp_Catalog_Rules::sanitize_reward( $raw );
    if ( '' === $clean['title'] ) {
      return [ 'success' => false, 'reason' => 'title_required' ];
    }
    $post_id = self::upsert_post( 'xp_accessory', $clean['title'], $clean['description'], $clean['active'], $id );
    if ( $post_id <= 0 ) {
      return [ 'success' => false, 'reason' => 'save_failed' ];
    }
    update_post_meta( $post_id, '_xp_accessory_gp_cost', $clean['gp_cost'] );
    update_post_meta( $post_id, '_xp_accessory_ap_to_unlock', $clean['min_ap'] );
    update_post_meta( $post_id, '_xp_accessory_stock', $clean['stock'] );
    update_post_meta( $post_id, '_xp_accessory_category', $clean['category'] );
    update_post_meta( $post_id, '_xp_accessory_icon', $clean['icon'] );

    return [ 'success' => true, 'item' => self::hydrate_reward( get_post( $post_id ) ) ];
  }

  public static function redeem_reward( int $reward_id, int $user_id ): array {
    $post = get_post( $reward_id );
    if ( ! is_object( $post ) || 'xp_accessory' !== (string) $post->post_type ) {
      return [ 'success' => false, 'reason' => 'reward_not_found' ];
    }
    $reward = self::hydrate_reward( $post );
    if ( ! $reward['active'] ) {
      return [ 'success' => false, 'reason' => 'reward_inactive' ];
    }
    if ( 0 === (int) $reward['stock'] ) {
      return [ 'success' => false, 'reason' => 'out_of_stock' ];
    }

    $stats   = Xophz_Compass_Xp_Players::get_user_stats( $user_id );
    $gp_bal  = (int) ( $stats['total_gp'] ?? 0 );
    $gp_cost = (int) $reward['gp_cost'];
    if ( $gp_bal < $gp_cost ) {
      return [ 'success' => false, 'reason' => 'insufficient_gp', 'available_gp' => $gp_bal, 'required_gp' => $gp_cost ];
    }

    $res = Xophz_Compass_Xp_Ledger::record( [
      'user_id'         => $user_id,
      'source_type'     => 'shop_redeem',
      'source_id'       => "xp_reward:{$reward_id}",
      'idempotency_key' => 'shop_redeem:' . $reward_id . ':' . $user_id . ':' . uniqid( '', true ),
      'xp_delta'        => 0,
      'ap_delta'        => 0,
      'gp_delta'        => -$gp_cost,
      'meta'            => [ 'reward_id' => $reward_id, 'title' => $reward['title'] ],
    ] );

    if ( (int) $reward['stock'] > 0 ) {
      update_post_meta( $reward_id, '_xp_accessory_stock', (int) $reward['stock'] - 1 );
    }

    do_action( 'xp_reward_redeemed', $reward_id, $user_id, $reward );
    do_action( 'xophz_compass_record_action', 'reward_redeemed', $user_id, [
      'reward_id' => $reward_id,
      'title'     => (string) $reward['title'],
      'gp_cost'   => $gp_cost,
    ] );

    return [ 'success' => true, 'reward' => self::hydrate_reward( get_post( $reward_id ) ), 'ledger' => $res ];
  }

  // --- PERKS & ABILITIES (xp_ability) ---

  public function rest_list_perks() {
    return rest_ensure_response( [ 'success' => true, 'items' => self::list_perks() ] );
  }

  public function rest_save_perk( $request ) {
    return rest_ensure_response( self::save_perk( $this->read_json( $request ), (int) $request->get_param( 'id' ) ) );
  }

  public function rest_delete_perk( $request ) {
    return rest_ensure_response( self::delete_post_item( (int) $request->get_param( 'id' ), 'xp_ability' ) );
  }

  public static function list_perks(): array {
    $posts = get_posts( [ 'post_type' => 'xp_ability', 'posts_per_page' => -1, 'post_status' => [ 'publish', 'draft' ], 'orderby' => 'date', 'order' => 'DESC' ] );
    return array_map( [ self::class, 'hydrate_perk' ], is_array( $posts ) ? $posts : [] );
  }

  public static function save_perk( array $raw, int $id = 0 ): array {
    $clean = Xophz_Compass_Xp_Catalog_Rules::sanitize_perk( $raw );
    if ( '' === $clean['title'] ) {
      return [ 'success' => false, 'reason' => 'title_required' ];
    }
    $post_id = self::upsert_post( 'xp_ability', $clean['title'], $clean['description'], $clean['active'], $id );
    if ( $post_id <= 0 ) {
      return [ 'success' => false, 'reason' => 'save_failed' ];
    }
    update_post_meta( $post_id, '_xp_ability_ap_to_unlock', $clean['ap_cost'] );
    update_post_meta( $post_id, '_xp_ability_window_days', $clean['window_days'] );
    update_post_meta( $post_id, '_xp_ability_repeat', $clean['window_days'] . ' days' );
    update_post_meta( $post_id, '_xp_ability_min_level', $clean['min_level'] );
    update_post_meta( $post_id, '_xp_ability_hook_key', $clean['hook_key'] );
    update_post_meta( $post_id, '_xp_ability_icon', $clean['icon'] );

    return [ 'success' => true, 'item' => self::hydrate_perk( get_post( $post_id ) ) ];
  }

  // --- BADGES (xp_badge) ---

  public function rest_list_badges() {
    return rest_ensure_response( [ 'success' => true, 'items' => self::list_badges() ] );
  }

  public function rest_save_badge( $request ) {
    return rest_ensure_response( self::save_badge( $this->read_json( $request ), (int) $request->get_param( 'id' ) ) );
  }

  public function rest_delete_badge( $request ) {
    return rest_ensure_response( self::delete_post_item( (int) $request->get_param( 'id' ), 'xp_badge' ) );
  }

  public function rest_grant_badge( $request ) {
    $badge_id = (int) $request->get_param( 'id' );
    $params   = $this->read_json( $request );
    $user_id  = (int) ( $params['user_id'] ?? 0 );
    return rest_ensure_response( self::grant_badge( $badge_id, $user_id ) );
  }

  public static function list_badges(): array {
    $posts = get_posts( [ 'post_type' => 'xp_badge', 'posts_per_page' => -1, 'post_status' => [ 'publish', 'draft' ], 'orderby' => 'date', 'order' => 'DESC' ] );
    return array_map( [ self::class, 'hydrate_badge' ], is_array( $posts ) ? $posts : [] );
  }

  public static function save_badge( array $raw, int $id = 0 ): array {
    $clean = Xophz_Compass_Xp_Catalog_Rules::sanitize_badge( $raw );
    if ( '' === $clean['title'] ) {
      return [ 'success' => false, 'reason' => 'title_required' ];
    }
    $post_id = self::upsert_post( 'xp_badge', $clean['title'], $clean['description'], $clean['active'], $id );
    if ( $post_id <= 0 ) {
      return [ 'success' => false, 'reason' => 'save_failed' ];
    }
    update_post_meta( $post_id, '_xp_badge_icon', $clean['icon'] );
    update_post_meta( $post_id, '_xp_badge_color', $clean['color'] );
    update_post_meta( $post_id, '_xp_badge_rarity', $clean['rarity'] );
    update_post_meta( $post_id, '_xp_badge_unlock_hint', $clean['unlock_hint'] );

    return [ 'success' => true, 'item' => self::hydrate_badge( get_post( $post_id ) ) ];
  }

  public static function grant_badge( int $badge_id, int $user_id ): array {
    if ( $badge_id <= 0 || $user_id <= 0 ) {
      return [ 'success' => false, 'reason' => 'invalid_args' ];
    }
    $json     = get_user_meta( $user_id, '_xp_unlocked_badges', true );
    $unlocked = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : [];
    if ( ! is_array( $unlocked ) ) {
      $unlocked = [];
    }
    if ( ! in_array( $badge_id, $unlocked, true ) ) {
      $unlocked[] = $badge_id;
      update_user_meta( $user_id, '_xp_unlocked_badges', wp_json_encode( $unlocked ) );
      do_action( 'xp_achievement_unlocked', $user_id, $badge_id );
    }
    return [ 'success' => true, 'user_id' => $user_id, 'badge_id' => $badge_id, 'unlocked_count' => count( $unlocked ) ];
  }

  // --- MEMBERS & AUDITED ADJUSTMENTS ---

  public function rest_list_members( $request ) {
    $search = (string) ( $request->get_param( 'search' ) ?? '' );
    $limit  = max( 1, min( 100, (int) ( $request->get_param( 'limit' ) ?? 50 ) ) );
    return rest_ensure_response( [ 'success' => true, 'items' => self::list_members( $search, $limit ) ] );
  }

  public function rest_adjust_member( $request ) {
    $user_id = (int) $request->get_param( 'id' );
    $params  = $this->read_json( $request );
    return rest_ensure_response( self::adjust_member( $user_id, $params, (int) get_current_user_id() ) );
  }

  public static function list_members( string $search = '', int $limit = 50 ): array {
    if ( ! function_exists( 'get_users' ) ) {
      return [];
    }
    $args = [ 'number' => $limit ];
    if ( '' !== trim( $search ) ) {
      $args['search']         = '*' . trim( $search ) . '*';
      $args['search_columns'] = [ 'user_login', 'user_email', 'display_name' ];
    }
    $users = get_users( $args );
    $rows  = [];
    foreach ( (array) $users as $u ) {
      $uid     = (int) ( $u->ID ?? 0 );
      $loyalty = Xophz_Compass_Xp_Commerce_Bridge::get_player_loyalty_summary( $uid );
      $badges  = get_user_meta( $uid, '_xp_unlocked_badges', true );
      $b_arr   = is_string( $badges ) && '' !== $badges ? json_decode( $badges, true ) : [];
      $rows[]  = array_merge( $loyalty, [
        'display_name' => (string) ( $u->display_name ?? $u->user_login ?? 'Member #' . $uid ),
        'user_login'   => (string) ( $u->user_login ?? '' ),
        'user_email'   => (string) ( $u->user_email ?? '' ),
        'avatar'       => function_exists( 'get_avatar_url' ) ? (string) get_avatar_url( $uid ) : '',
        'badge_count'  => is_array( $b_arr ) ? count( $b_arr ) : 0,
      ] );
    }
    usort( $rows, static fn( array $a, array $b ): int => $b['total_xp'] <=> $a['total_xp'] );
    return $rows;
  }

  public static function adjust_member( int $user_id, array $raw, int $actor_id = 0 ): array {
    $clean = Xophz_Compass_Xp_Catalog_Rules::sanitize_member_adjustment( $raw );
    if ( $user_id <= 0 || ! $clean['has_delta'] ) {
      return [ 'success' => false, 'reason' => 'invalid_adjustment' ];
    }
    $res = Xophz_Compass_Xp_Ledger::record( [
      'user_id'           => $user_id,
      'source_type'       => 'admin',
      'source_id'         => "admin_adjust:{$actor_id}",
      'idempotency_key'   => 'admin_adjust:' . $user_id . ':' . uniqid( '', true ),
      'xp_delta'          => $clean['xp_delta'],
      'ap_delta'          => $clean['ap_delta'],
      'gp_delta'          => $clean['gp_delta'],
      'allow_negative_gp' => true,
      'meta'              => [ 'actor_id' => $actor_id, 'reason' => $clean['reason'] ],
    ] );
    return [
      'success' => ! empty( $res['recorded'] ),
      'loyalty' => Xophz_Compass_Xp_Commerce_Bridge::get_player_loyalty_summary( $user_id ),
      'ledger'  => $res,
    ];
  }

  // --- HYDRATION & HELPERS ---

  private static function hydrate_task( $post ): array {
    $id      = (int) $post->ID;
    $raw_c   = get_post_meta( $id, '_xp_achievement_custom_rewards', true );
    $decoded = is_string( $raw_c ) && '' !== $raw_c ? json_decode( $raw_c, true ) : [];
    return [
      'id'             => $id,
      'title'          => (string) $post->post_title,
      'description'    => (string) $post->post_content,
      'xp'             => (int) get_post_meta( $id, '_xp_achievement_xp', true ),
      'gp'             => (int) get_post_meta( $id, '_xp_achievement_gp', true ),
      'ap'             => (int) get_post_meta( $id, '_xp_achievement_ap', true ),
      'custom_rewards' => is_array( $decoded ) ? $decoded : [],
      'repeat_every'   => (string) ( get_post_meta( $id, '_xp_achievement_repeat_every', true ) ?: 'anytime' ),
      'repeat_count'   => max( 1, (int) ( get_post_meta( $id, '_xp_achievement_repeat_count', true ) ?: 1 ) ),
      'category'       => (string) ( get_post_meta( $id, '_xp_achievement_category', true ) ?: 'General' ),
      'icon'           => (string) ( get_post_meta( $id, '_xp_achievement_icon', true ) ?: 'fad fa-check-circle' ),
      'active'         => 'publish' === (string) $post->post_status,
    ];
  }

  private static function hydrate_reward( $post ): array {
    $id        = (int) $post->ID;
    $raw_stock = get_post_meta( $id, '_xp_accessory_stock', true );
    return [
      'id'          => $id,
      'title'       => (string) $post->post_title,
      'description' => (string) $post->post_content,
      'gp_cost'     => (int) get_post_meta( $id, '_xp_accessory_gp_cost', true ),
      'min_ap'      => (int) get_post_meta( $id, '_xp_accessory_ap_to_unlock', true ),
      'stock'       => '' === (string) $raw_stock ? -1 : (int) $raw_stock,
      'category'    => (string) ( get_post_meta( $id, '_xp_accessory_category', true ) ?: 'Rewards' ),
      'icon'        => (string) ( get_post_meta( $id, '_xp_accessory_icon', true ) ?: 'fad fa-gift' ),
      'active'      => 'publish' === (string) $post->post_status,
    ];
  }

  private static function hydrate_perk( $post ): array {
    $id = (int) $post->ID;
    return [
      'id'          => $id,
      'title'       => (string) $post->post_title,
      'description' => (string) $post->post_content,
      'ap_cost'     => (int) get_post_meta( $id, '_xp_ability_ap_to_unlock', true ),
      'window_days' => max( 1, (int) ( get_post_meta( $id, '_xp_ability_window_days', true ) ?: 30 ) ),
      'min_level'   => max( 1, (int) ( get_post_meta( $id, '_xp_ability_min_level', true ) ?: 1 ) ),
      'hook_key'    => (string) get_post_meta( $id, '_xp_ability_hook_key', true ),
      'icon'        => (string) ( get_post_meta( $id, '_xp_ability_icon', true ) ?: 'fad fa-bolt' ),
      'active'      => 'publish' === (string) $post->post_status,
    ];
  }

  private static function hydrate_badge( $post ): array {
    $id = (int) $post->ID;
    return [
      'id'          => $id,
      'title'       => (string) $post->post_title,
      'description' => (string) $post->post_content,
      'icon'        => (string) ( get_post_meta( $id, '_xp_badge_icon', true ) ?: 'fad fa-award' ),
      'color'       => (string) ( get_post_meta( $id, '_xp_badge_color', true ) ?: 'cyan' ),
      'rarity'      => (string) ( get_post_meta( $id, '_xp_badge_rarity', true ) ?: 'common' ),
      'unlock_hint' => (string) get_post_meta( $id, '_xp_badge_unlock_hint', true ),
      'active'      => 'publish' === (string) $post->post_status,
    ];
  }

  private static function upsert_post( string $post_type, string $title, string $content, bool $active, int $id ): int {
    $data = [
      'post_type'    => $post_type,
      'post_title'   => $title,
      'post_content' => $content,
      'post_status'  => $active ? 'publish' : 'draft',
    ];
    if ( $id > 0 ) {
      $data['ID'] = $id;
      $res = wp_update_post( $data, true );
    } else {
      $res = wp_insert_post( $data, true );
    }
    return is_wp_error( $res ) ? 0 : (int) $res;
  }

  private static function delete_post_item( int $id, string $expected_type ): array {
    $post = get_post( $id );
    if ( ! is_object( $post ) || $expected_type !== (string) $post->post_type ) {
      return [ 'success' => false, 'reason' => 'not_found' ];
    }
    wp_delete_post( $id, true );
    return [ 'success' => true, 'deleted_id' => $id ];
  }

  private function read_json( $request ): array {
    $p = $request->get_json_params();
    return is_array( $p ) ? $p : [];
  }

  private function resolve_target_user( array $params ): int {
    if ( $this->can_manage_catalog() && ! empty( $params['user_id'] ) ) {
      return (int) $params['user_id'];
    }
    return (int) get_current_user_id();
  }
}
