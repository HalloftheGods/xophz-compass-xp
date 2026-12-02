<?php

/**
 * The admin-specific functionality for XP Goals and Evaluation Engine.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/admin
 */

class Xophz_Compass_Xp_Goals {

  private $plugin_name;
  private $version;
  private array $registered_dynamic_hooks = [];
  private array $last_evaluation = [ 'evaluated' => false, 'won_goals' => [], 'results' => [] ];

  public $action_hooks = [
    'init' => 'register_xp_goal_cpt',
    'add_meta_boxes' => 'add_goal_meta_boxes',
    'save_post_xp_goal' => ['save_goal_meta', 10, 3],
    'xophz_compass_record_action' => ['evaluate_goals', 20, 3],
    'rest_api_init' => 'register_goal_rest_routes',
    'wp_loaded' => 'register_dynamic_hooks',
  ];

  public function __construct( $plugin_name, $version ) {
    $this->plugin_name = $plugin_name;
    $this->version = $version;
  }

  /**
   * Register the xp_goal Custom Post Type.
   */
  public function register_xp_goal_cpt() {
    $labels = array(
      'name'               => __( 'XP Goals', 'post type general name', 'xophz-compass-xp' ),
      'singular_name'      => __( 'XP Goal', 'post type singular name', 'xophz-compass-xp' ),
      'menu_name'          => __( 'XP Goals', 'admin menu', 'xophz-compass-xp' ),
      'name_admin_bar'     => __( 'XP Goal', 'add new on admin bar', 'xophz-compass-xp' ),
      'add_new'            => __( 'Add New', 'xp_goal', 'xophz-compass-xp' ),
      'add_new_item'       => __( 'Add New XP Goal', 'xophz-compass-xp' ),
      'new_item'           => __( 'New XP Goal', 'xophz-compass-xp' ),
      'edit_item'          => __( 'Edit XP Goal', 'xophz-compass-xp' ),
      'view_item'          => __( 'View XP Goal', 'xophz-compass-xp' ),
      'all_items'          => __( 'All XP Goals', 'xophz-compass-xp' ),
      'search_items'       => __( 'Search XP Goals', 'xophz-compass-xp' ),
      'not_found'          => __( 'No XP Goals found.', 'xophz-compass-xp' ),
      'not_found_in_trash' => __( 'No XP Goals found in Trash.', 'xophz-compass-xp' )
    );

    $args = array(
      'labels'             => $labels,
      'description'        => __( 'A robust gamification goal with criteria and rewards.', 'xophz-compass-xp' ),
      'public'             => false,
      'publicly_queryable' => false,
      'show_ui'            => true,
      'show_in_menu'       => true,
      'show_in_rest'       => true,
      'query_var'          => true,
      'capability_type'    => 'post',
      'has_archive'        => false,
      'hierarchical'       => false,
      'menu_position'      => null,
      'menu_icon'          => 'dashicons-flag',
      'supports'           => array( 'title', 'editor' )
    );

    register_post_type( 'xp_goal', $args );
  }

  /**
   * Scan active goals for wp_hook requirements and attach dynamic listeners
   */
  public function register_dynamic_hooks() {
    $goals = get_posts( array(
      'post_type'      => 'xp_goal',
      'post_status'    => 'publish',
      'posts_per_page' => -1,
    ) );
    if ( ! is_array( $goals ) ) return;

    foreach ( $goals as $goal ) {
      $config_raw = get_post_meta( $goal->ID, '_goal_config', true );
      if ( empty( $config_raw ) ) {
        $config_raw = get_post_meta( $goal->ID, '_xp_goal_config', true );
      }
      if ( empty( $config_raw ) ) continue;

      $config = is_array( $config_raw ) ? $config_raw : json_decode( (string) $config_raw, true );
      $reqs   = is_array( $config['requirements'] ?? null ) ? $config['requirements'] : [];

      foreach ( $reqs as $req ) {
        if ( ( $req['rule'] ?? '' ) !== 'wp_hook' ) continue;
        $hook_name = sanitize_text_field( (string) ( $req['hook_name'] ?? '' ) );
        if ( '' === $hook_name || in_array( $hook_name, $this->registered_dynamic_hooks, true ) ) continue;

        add_action( $hook_name, function( ...$args ) use ( $hook_name ) {
          $extracted = Xophz_Compass_Xp_Goal_Evaluator::extract_hook_user_id( $hook_name, $args );
          $user_id   = (int) ( $extracted['user_id'] ?? 0 );
          if ( $user_id > 0 ) {
            $payload = array_merge( [ 'hook_args' => $args ], $extracted['payload'] ?? [] );
            $this->evaluate_goals( 'wp_hook:' . $hook_name, $user_id, $payload );
          }
        }, 10, 10 );

        $this->registered_dynamic_hooks[] = $hook_name;
      }
    }
  }

  public function can_manage_goals(): bool {
    return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
  }

  public function register_goal_rest_routes() {
    register_rest_route( 'xp/v1', '/goals', array(
      array(
        'methods'             => 'GET',
        'callback'            => array( $this, 'rest_get_goals' ),
        'permission_callback' => function() { return is_user_logged_in(); },
      ),
      array(
        'methods'             => 'POST',
        'callback'            => array( $this, 'rest_create_goal' ),
        'permission_callback' => array( $this, 'can_manage_goals' ),
      )
    ));

    register_rest_route( 'xp/v1', '/goals/(?P<id>\d+)', array(
      array(
        'methods'             => 'POST',
        'callback'            => array( $this, 'rest_update_goal' ),
        'permission_callback' => array( $this, 'can_manage_goals' ),
      ),
      array(
        'methods'             => 'DELETE',
        'callback'            => array( $this, 'rest_delete_goal' ),
        'permission_callback' => array( $this, 'can_manage_goals' ),
      )
    ));

    register_rest_route( 'xp/v1', '/goals/simulate', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'rest_simulate_goals' ),
      'permission_callback' => array( $this, 'can_manage_goals' ),
    ));
  }

  public function rest_delete_goal( $request ) {
    $post_id = (int) $request->get_param( 'id' );
    $post    = get_post( $post_id );
    if ( ! $post || 'xp_goal' !== $post->post_type ) {
      return new WP_Error( 'not_found', 'Goal not found', array( 'status' => 404 ) );
    }
    wp_delete_post( $post_id, true );
    return rest_ensure_response( array( 'success' => true, 'deleted_id' => $post_id ) );
  }

  public function rest_simulate_goals( $request ) {
    $params      = $request->get_json_params();
    $action_slug = sanitize_text_field( (string) ( $params['action_slug'] ?? '' ) );
    $user_id     = absint( $params['user_id'] ?? get_current_user_id() );
    $payload     = is_array( $params['payload'] ?? null ) ? $params['payload'] : [];
    $commit      = ! empty( $params['commit'] );
    $now_ts      = isset( $params['timestamp'] ) && is_numeric( $params['timestamp'] ) ? (int) $params['timestamp'] : null;

    if ( '' === $action_slug || $user_id <= 0 ) {
      return new WP_Error( 'invalid_args', 'action_slug and user_id are required', array( 'status' => 400 ) );
    }

    return rest_ensure_response( $this->simulate_action( $action_slug, $user_id, $payload, $commit, $now_ts ) );
  }

  public function rest_get_goals() {
    $goals = get_posts( array(
      'post_type'      => 'xp_goal',
      'posts_per_page' => -1,
      'post_status'    => array('publish', 'draft'),
    ));

    $formatted = array();
    foreach ( $goals as $g ) {
      $config_json = get_post_meta( $g->ID, '_goal_config', true );
      $config = empty($config_json) ? array('requirements'=>array(), 'outcomes'=>array()) : json_decode($config_json, true);
      
      $formatted[] = array(
        'id'          => $g->ID,
        'title'       => $g->post_title,
        'status'      => $g->post_status,
        'config'      => $config
      );
    }
    return rest_ensure_response( $formatted );
  }

  public function rest_create_goal( $request ) {
    $title = sanitize_text_field( $request->get_param( 'title' ) ?: 'New Goal' );
    $status = sanitize_text_field( $request->get_param( 'status' ) ?: 'publish' );
    $config = $request->get_param( 'config' );

    $post_id = wp_insert_post( array(
      'post_title'  => $title,
      'post_type'   => 'xp_goal',
      'post_status' => $status
    ) );

    if ( is_wp_error( $post_id ) ) {
      return new WP_Error( 'create_failed', 'Failed to create goal', array( 'status' => 500 ) );
    }

    if ( ! empty( $config ) && is_array( $config ) ) {
      update_post_meta( $post_id, '_goal_config', wp_json_encode( $config ) );
    }

    return rest_ensure_response( array(
      'id' => $post_id,
      'title' => $title,
      'status' => $status,
      'config' => $config
    ) );
  }

  public function rest_update_goal( $request ) {
    $post_id = (int) $request->get_param( 'id' );
    $post = get_post( $post_id );

    if ( ! $post || $post->post_type !== 'xp_goal' ) {
      return new WP_Error( 'not_found', 'Goal not found', array( 'status' => 404 ) );
    }

    $title = $request->get_param( 'title' );
    $status = $request->get_param( 'status' );
    $config = $request->get_param( 'config' );

    $update_args = array(
      'ID' => $post_id
    );

    if ( $title !== null ) $update_args['post_title'] = sanitize_text_field( $title );
    if ( $status !== null ) $update_args['post_status'] = sanitize_text_field( $status );

    if ( count( $update_args ) > 1 ) {
      wp_update_post( $update_args );
    }

    if ( $config !== null && is_array( $config ) ) {
      update_post_meta( $post_id, '_goal_config', wp_json_encode( $config ) );
    }

    // Return updated data
    $updated_config_json = get_post_meta( $post_id, '_goal_config', true );
    return rest_ensure_response( array(
      'id' => $post_id,
      'title' => get_the_title( $post_id ),
      'status' => get_post_status( $post_id ),
      'config' => json_decode( $updated_config_json, true )
    ) );
  }

  public function add_goal_meta_boxes() {
    add_meta_box(
      'xp_goal_config_box',
      __( 'Goal Configuration (JSON)', 'xophz-compass-xp' ),
      [ $this, 'render_goal_config_box' ],
      'xp_goal',
      'normal',
      'high'
    );
  }

  public function render_goal_config_box( $post ) {
    wp_nonce_field( 'xp_goal_config_save', 'xp_goal_config_nonce' );

    $config_json = get_post_meta( $post->ID, '_goal_config', true );
    if ( empty($config_json) ) {
      $default_config = [
        'frequency' => 'one_time',
        'requirements' => [
          [
            'rule' => 'metric_threshold',
            'action_slug' => 'example_action',
            'operator' => '>=',
            'target' => 5
          ]
        ],
        'outcomes' => [
          [
            'type' => 'points',
            'amount' => 100,
            'point_type' => 'xp'
          ]
        ]
      ];
      $config_json = wp_json_encode($default_config, JSON_PRETTY_PRINT);
    } else if ( is_array($config_json) ) {
       $config_json = wp_json_encode($config_json, JSON_PRETTY_PRINT);
    }
    ?>
    <p>Define the Requirements and Outcomes for this goal.</p>
    <textarea id="xp_goal_config" name="xp_goal_config" rows="15" style="width: 100%; font-family: monospace; background: #1e1e1e; color: #a6e22e; padding: 10px; border-radius: 4px;"><?php echo esc_textarea( $config_json ); ?></textarea>
    <?php
  }

  public function save_goal_meta( $post_id, $post, $update ) {
    if ( ! isset( $_POST['xp_goal_config_nonce'] ) || ! wp_verify_nonce( $_POST['xp_goal_config_nonce'], 'xp_goal_config_save' ) ) {
      return;
    }
    if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;

    if ( isset( $_POST['xp_goal_config'] ) ) {
      $json = wp_unslash( $_POST['xp_goal_config'] );
      // Validate JSON
      $decoded = json_decode( $json, true );
      if ( json_last_error() === JSON_ERROR_NONE ) {
        // We store it as a json string for easy editing
        update_post_meta( $post_id, '_goal_config', $json );
      }
    }
  }

  /**
   * The Goals Evaluation Engine.
   * Runs whenever an xp_log is recorded.
   */
  public function simulate_action( string $action_slug, int $user_id, array $payload = [], bool $commit = false, ?int $now_ts = null ): array {
    $ts = null !== $now_ts ? $now_ts : (int) current_time( 'timestamp' );

    if ( $commit ) {
      if ( null !== $now_ts ) {
        $eval = $this->evaluate_goals( $action_slug, $user_id, $payload, $ts, 0 );
      } else {
        $this->last_evaluation = [ 'evaluated' => false, 'won_goals' => [], 'results' => [] ];
        do_action( 'xophz_compass_record_action', $action_slug, $user_id, $payload );
        $eval = ! empty( $this->last_evaluation['evaluated'] )
          ? $this->last_evaluation
          : $this->evaluate_goals( $action_slug, $user_id, $payload, $ts, 0 );
      }
      return [
        'success'     => true,
        'commit'      => true,
        'action_slug' => $action_slug,
        'user_id'     => $user_id,
        'won_goals'   => $eval['won_goals'] ?? [],
        'results'     => $eval['results'] ?? [],
        'stats'       => class_exists( 'Xophz_Compass_Xp_Players' ) ? Xophz_Compass_Xp_Players::get_user_stats( $user_id ) : [],
      ];
    }

    $goals     = $this->load_published_goals();
    $won_ids   = $this->read_won_goal_ids( $user_id );
    $won_goals = [];
    $traces    = [];

    foreach ( $goals as $goal ) {
      $config = $this->decode_goal_config( $goal->ID );
      if ( ! is_array( $config ) ) continue;
      $freq     = (string) ( $config['frequency'] ?? 'one_time' );
      $eligible = Xophz_Compass_Xp_Goal_Evaluator::is_frequency_eligible( (int) $goal->ID, $freq, $user_id, $won_ids, $ts );
      $eval     = Xophz_Compass_Xp_Goal_Evaluator::evaluate_all( $config, $user_id, $action_slug, $payload, $ts, true );
      $would    = $eligible && ! empty( $eval['passed'] );
      if ( $would ) {
        $won_goals[] = [ 'goal_id' => (int) $goal->ID, 'title' => (string) $goal->post_title, 'outcomes' => $config['outcomes'] ?? [] ];
      }
      $traces[] = [
        'goal_id'  => (int) $goal->ID,
        'title'    => (string) $goal->post_title,
        'eligible' => $eligible,
        'passed'   => $would,
        'checks'   => $eval['checks'],
        'outcomes' => $config['outcomes'] ?? [],
      ];
    }

    return [
      'success'     => true,
      'commit'      => false,
      'action_slug' => $action_slug,
      'user_id'     => $user_id,
      'won_goals'   => $won_goals,
      'results'     => $traces,
      'stats'       => class_exists( 'Xophz_Compass_Xp_Players' ) ? Xophz_Compass_Xp_Players::get_user_stats( $user_id ) : [],
    ];
  }

  /**
   * The Goals Evaluation Engine.
   * Runs whenever xophz_compass_record_action fires or during cascading milestone wins.
   */
  public function evaluate_goals( $action_name, $user_id, $payload = [], $now_ts = null, int $depth = 0 ) {
    $uid = (int) $user_id;
    if ( $uid <= 0 ) {
      return [ 'evaluated' => false, 'won_goals' => [], 'results' => [] ];
    }

    $ts         = null !== $now_ts ? (int) $now_ts : (int) current_time( 'timestamp' );
    $clean_name = sanitize_text_field( (string) $action_name );
    $safe_pay   = is_array( $payload ) ? $payload : [];

    if ( 0 === $depth ) {
      Xophz_Compass_Xp_Goal_Evaluator::record_action_metrics( $uid, $clean_name, $safe_pay, $ts );
    }

    $goals     = $this->load_published_goals();
    $won_ids   = $this->read_won_goal_ids( $uid );
    $won_goals = [];
    $traces    = [];

    foreach ( $goals as $goal ) {
      $config = $this->decode_goal_config( $goal->ID );
      if ( ! is_array( $config ) ) continue;

      $frequency = (string) ( $config['frequency'] ?? 'one_time' );
      $eligible  = Xophz_Compass_Xp_Goal_Evaluator::is_frequency_eligible( (int) $goal->ID, $frequency, $uid, $won_ids, $ts );
      if ( ! $eligible ) {
        $traces[] = [ 'goal_id' => (int) $goal->ID, 'title' => (string) $goal->post_title, 'eligible' => false, 'passed' => false, 'checks' => [] ];
        continue;
      }

      $eval   = Xophz_Compass_Xp_Goal_Evaluator::evaluate_all( $config, $uid, $clean_name, $safe_pay, $ts, false );
      $passed = ! empty( $eval['passed'] );
      $traces[] = [
        'goal_id'  => (int) $goal->ID,
        'title'    => (string) $goal->post_title,
        'eligible' => true,
        'passed'   => $passed,
        'checks'   => $eval['checks'],
      ];

      if ( ! $passed ) continue;

      if ( ! in_array( (int) $goal->ID, $won_ids, true ) ) {
        $won_ids[] = (int) $goal->ID;
        update_user_meta( $uid, '_xp_won_goals', wp_json_encode( $won_ids ) );
      }
      update_user_meta( $uid, '_xp_goal_last_won_' . $goal->ID, $ts );

      $outcomes = is_array( $config['outcomes'] ?? null ) ? $config['outcomes'] : [];
      Xophz_Compass_Xp_Goal_Evaluator::apply_outcomes( $outcomes, $uid, (int) $goal->ID, (string) $goal->post_title, $ts );
      do_action( 'xophz_compass_goal_won', $uid, (int) $goal->ID, (string) $goal->post_title );

      $won_goals[] = [ 'goal_id' => (int) $goal->ID, 'title' => (string) $goal->post_title, 'outcomes' => $outcomes ];
    }

    if ( ! empty( $won_goals ) && $depth < 3 ) {
      $chain     = $this->evaluate_goals( '__goal_chain__', $uid, [], $ts, $depth + 1 );
      $won_goals = array_merge( $won_goals, $chain['won_goals'] ?? [] );
    }

    $summary = [ 'evaluated' => true, 'won_goals' => $won_goals, 'results' => $traces ];
    $this->last_evaluation = $summary;
    return $summary;
  }

  private function load_published_goals(): array {
    $posts = get_posts( [
      'post_type'      => 'xp_goal',
      'posts_per_page' => -1,
      'post_status'    => 'publish',
      'orderby'        => 'ID',
      'order'          => 'ASC',
    ] );
    return is_array( $posts ) ? $posts : [];
  }

  private function read_won_goal_ids( int $user_id ): array {
    $raw = get_user_meta( $user_id, '_xp_won_goals', true );
    $arr = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : [];
    return is_array( $arr ) ? array_map( 'intval', $arr ) : [];
  }

  private function decode_goal_config( int $goal_id ): ?array {
    $raw = get_post_meta( $goal_id, '_goal_config', true );
    if ( empty( $raw ) ) return null;
    $cfg = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
    return is_array( $cfg ) ? $cfg : null;
  }


}
