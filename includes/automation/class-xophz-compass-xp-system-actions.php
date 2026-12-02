<?php

/**
 * Built-in catalog of pre-existing COMPASS, WordPress, Bazaar, XP, and game actions.
 *
 * Allows administrators to adopt existing event streams into Action Builder and pick
 * live actions, system hooks, or registered stats directly inside Goal Builder.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/automation
 */

class Xophz_Compass_Xp_System_Actions {

  /**
   * Normalize an action slug while preserving underscores and hyphens.
   */
  public static function sanitize_slug( string $raw ): string {
    $clean = strtolower( trim( $raw ) );
    $clean = (string) preg_replace( '/[^a-z0-9:_-]+/', '_', $clean );
    $clean = (string) preg_replace( '/_+/', '_', $clean );
    return trim( $clean, '_' );
  }

  /**
   * Built-in actions already emitted across the COMPASS suite and WordPress core.
   *
   * @return array<int, array<string, mixed>>
   */
  public static function get_builtin_catalog(): array {
    return [
      [
        'action_slug' => 'bazaar_pos_purchase',
        'title'       => 'Bazaar POS Purchase',
        'category'    => 'Commerce',
        'source'      => 'builtin',
        'icon'        => 'fas fa-cash-register',
        'description' => 'Fired automatically whenever a Bazaar POS checkout finishes.',
        'wp_hook'     => 'xophz_compass_bazaar_pos_checkout_completed',
        'data_schema' => [
          [ 'key' => 'total', 'type' => 'number', 'description' => 'Order total in store currency' ],
          [ 'key' => 'order_id', 'type' => 'number', 'description' => 'WooCommerce order ID' ],
          [ 'key' => 'payment_method', 'type' => 'string', 'description' => 'Payment gateway slug' ],
        ],
      ],
      [
        'action_slug' => 'woocommerce_payment_complete',
        'title'       => 'WooCommerce Payment Complete',
        'category'    => 'Commerce',
        'source'      => 'builtin',
        'icon'        => 'fas fa-credit-card',
        'description' => 'Fired when an online WooCommerce payment completes.',
        'wp_hook'     => 'woocommerce_payment_complete',
        'data_schema' => [
          [ 'key' => 'total', 'type' => 'number', 'description' => 'Order total in store currency' ],
          [ 'key' => 'order_id', 'type' => 'number', 'description' => 'WooCommerce order ID' ],
        ],
      ],
      [
        'action_slug' => 'woocommerce_order_status_completed',
        'title'       => 'WooCommerce Order Completed',
        'category'    => 'Commerce',
        'source'      => 'builtin',
        'icon'        => 'fas fa-bag-shopping',
        'description' => 'Fired when an order transitions to completed.',
        'wp_hook'     => 'woocommerce_order_status_completed',
        'data_schema' => [
          [ 'key' => 'total', 'type' => 'number', 'description' => 'Order total in store currency' ],
          [ 'key' => 'order_id', 'type' => 'number', 'description' => 'WooCommerce order ID' ],
        ],
      ],
      [
        'action_slug' => 'user_register',
        'title'       => 'New Account Signup',
        'category'    => 'Site & Social',
        'source'      => 'builtin',
        'icon'        => 'fas fa-user-plus',
        'description' => 'Fired when a new user account is created.',
        'wp_hook'     => 'user_register',
        'data_schema' => [
          [ 'key' => 'user_id', 'type' => 'number', 'description' => 'Registered WordPress user ID' ],
        ],
      ],
      [
        'action_slug' => 'wp_login',
        'title'       => 'Member Login',
        'category'    => 'Site & Social',
        'source'      => 'builtin',
        'icon'        => 'fas fa-right-to-bracket',
        'description' => 'Fired when a member signs in to the site.',
        'wp_hook'     => 'wp_login',
        'data_schema' => [
          [ 'key' => 'user_login', 'type' => 'string', 'description' => 'Username logging in' ],
        ],
      ],
      [
        'action_slug' => 'newsletter_subscribed',
        'title'       => 'Newsletter Opt-In',
        'category'    => 'Site & Social',
        'source'      => 'builtin',
        'icon'        => 'fas fa-envelope-open-text',
        'description' => 'Emitted when a member subscribes to newsletter updates.',
        'wp_hook'     => 'xophz_compass_newsletter_subscribed',
        'data_schema' => [
          [ 'key' => 'rule_slug', 'type' => 'string', 'description' => 'Matched site trigger slug' ],
        ],
      ],
      [
        'action_slug' => 'sms_subscribed',
        'title'       => 'SMS Opt-In',
        'category'    => 'Site & Social',
        'source'      => 'builtin',
        'icon'        => 'fas fa-mobile-screen',
        'description' => 'Emitted when a member opts in to SMS alerts.',
        'wp_hook'     => 'xophz_compass_sms_subscribed',
        'data_schema' => [
          [ 'key' => 'rule_slug', 'type' => 'string', 'description' => 'Matched site trigger slug' ],
        ],
      ],
      [
        'action_slug' => 'comment_approved',
        'title'       => 'Comment Approved',
        'category'    => 'Site & Social',
        'source'      => 'builtin',
        'icon'        => 'fas fa-comments',
        'description' => 'Emitted when a member comment is published or approved.',
        'wp_hook'     => '',
        'data_schema' => [
          [ 'key' => 'comment_id', 'type' => 'number', 'description' => 'WordPress comment ID' ],
          [ 'key' => 'post_id', 'type' => 'number', 'description' => 'Post ID commented on' ],
        ],
      ],
      [
        'action_slug' => 'product_review',
        'title'       => 'Verified Product Review',
        'category'    => 'Site & Social',
        'source'      => 'builtin',
        'icon'        => 'fas fa-star',
        'description' => 'Emitted when a verified customer leaves a WooCommerce product review.',
        'wp_hook'     => '',
        'data_schema' => [
          [ 'key' => 'comment_id', 'type' => 'number', 'description' => 'Review comment ID' ],
          [ 'key' => 'product_id', 'type' => 'number', 'description' => 'Reviewed product ID' ],
        ],
      ],
      [
        'action_slug' => 'referral_converted',
        'title'       => 'Referral Converted',
        'category'    => 'Site & Social',
        'source'      => 'builtin',
        'icon'        => 'fas fa-user-group',
        'description' => 'Emitted when a referral converts on a qualifying first order.',
        'wp_hook'     => '',
        'data_schema' => [
          [ 'key' => 'order_id', 'type' => 'number', 'description' => 'Qualifying order ID' ],
          [ 'key' => 'peer_id', 'type' => 'number', 'description' => 'Counterparty user ID' ],
          [ 'key' => 'side', 'type' => 'string', 'description' => 'referrer or referee' ],
        ],
      ],
      [
        'action_slug' => 'level_up',
        'title'       => 'XP Level Up',
        'category'    => 'XP Core',
        'source'      => 'builtin',
        'icon'        => 'fas fa-arrow-up-right-dots',
        'description' => 'Emitted whenever a member advances to a higher XP level.',
        'wp_hook'     => '',
        'data_schema' => [
          [ 'key' => 'new_level', 'type' => 'number', 'description' => 'Newly reached XP level' ],
          [ 'key' => 'site_id', 'type' => 'number', 'description' => 'Site ID' ],
        ],
      ],
      [
        'action_slug' => 'task_completed',
        'title'       => 'Task Completed',
        'category'    => 'XP Core',
        'source'      => 'builtin',
        'icon'        => 'fas fa-check-double',
        'description' => 'Emitted when a catalog task or chore is completed.',
        'wp_hook'     => '',
        'data_schema' => [
          [ 'key' => 'task_id', 'type' => 'number', 'description' => 'Completed task post ID' ],
          [ 'key' => 'title', 'type' => 'string', 'description' => 'Task title' ],
          [ 'key' => 'category', 'type' => 'string', 'description' => 'Task category' ],
          [ 'key' => 'task_xp', 'type' => 'number', 'description' => 'XP awarded by task' ],
        ],
      ],
      [
        'action_slug' => 'reward_redeemed',
        'title'       => 'Reward Shop Redeemed',
        'category'    => 'XP Core',
        'source'      => 'builtin',
        'icon'        => 'fas fa-gift',
        'description' => 'Emitted when a member spends GP on a Reward Shop item.',
        'wp_hook'     => '',
        'data_schema' => [
          [ 'key' => 'reward_id', 'type' => 'number', 'description' => 'Reward post ID' ],
          [ 'key' => 'title', 'type' => 'string', 'description' => 'Reward title' ],
          [ 'key' => 'gp_cost', 'type' => 'number', 'description' => 'GP spent on reward' ],
        ],
      ],
      [
        'action_slug' => 'dal_claimed_stamp',
        'title'       => 'DAL Stamp Claimed',
        'category'    => 'Dodo Air',
        'source'      => 'builtin',
        'icon'        => 'fas fa-stamp',
        'description' => 'Emitted when a passenger stamps their flight passport.',
        'wp_hook'     => '',
        'data_schema' => [
          [ 'key' => 'stamp_id', 'type' => 'string', 'description' => 'Passport stamp identifier' ],
        ],
      ],
      [
        'action_slug' => 'dal_hosted_flight',
        'title'       => 'DAL Flight Hosted',
        'category'    => 'Dodo Air',
        'source'      => 'builtin',
        'icon'        => 'fas fa-plane-departure',
        'description' => 'Emitted when a member hosts an island flight.',
        'wp_hook'     => '',
        'data_schema' => [],
      ],
      [
        'action_slug' => 'dal_boarded_flight',
        'title'       => 'DAL Flight Boarded',
        'category'    => 'Dodo Air',
        'source'      => 'builtin',
        'icon'        => 'fas fa-plane-arrival',
        'description' => 'Emitted when a member boards a hosted flight.',
        'wp_hook'     => '',
        'data_schema' => [],
      ],
      [
        'action_slug' => 'dal_gave_rating',
        'title'       => 'DAL Flight Rated',
        'category'    => 'Dodo Air',
        'source'      => 'builtin',
        'icon'        => 'fas fa-thumbs-up',
        'description' => 'Emitted when a passenger rates a completed flight.',
        'wp_hook'     => '',
        'data_schema' => [],
      ],
      [
        'action_slug' => 'dal_dream_rated',
        'title'       => 'DAL Dream Island Rated',
        'category'    => 'Dodo Air',
        'source'      => 'builtin',
        'icon'        => 'fas fa-cloud',
        'description' => 'Emitted when a member rates a Dream address.',
        'wp_hook'     => '',
        'data_schema' => [],
      ],
      [
        'action_slug' => 'unlock_diy_recipe',
        'title'       => 'Unlocked DIY Recipe',
        'category'    => 'Cozy & Villagers',
        'source'      => 'builtin',
        'icon'        => 'fas fa-hammer',
        'description' => 'Emitted when a player logs a new DIY recipe unlock.',
        'wp_hook'     => '',
        'data_schema' => [ [ 'key' => 'recipe_id', 'type' => 'string', 'description' => 'Recipe identifier' ] ],
      ],
      [
        'action_slug' => 'add_resident',
        'title'       => 'Added Island Resident',
        'category'    => 'Cozy & Villagers',
        'source'      => 'builtin',
        'icon'        => 'fas fa-house-user',
        'description' => 'Emitted when a resident moves onto the island.',
        'wp_hook'     => '',
        'data_schema' => [ [ 'key' => 'villager_id', 'type' => 'string', 'description' => 'Villager ID' ] ],
      ],
      [
        'action_slug' => 'add_best_friend',
        'title'       => 'Marked Best Friend',
        'category'    => 'Cozy & Villagers',
        'source'      => 'builtin',
        'icon'        => 'fas fa-heart',
        'description' => 'Emitted when a villager becomes a best friend.',
        'wp_hook'     => '',
        'data_schema' => [ [ 'key' => 'villager_id', 'type' => 'string', 'description' => 'Villager ID' ] ],
      ],
      [
        'action_slug' => 'catch_critter',
        'title'       => 'Caught Critter',
        'category'    => 'Cozy & Villagers',
        'source'      => 'builtin',
        'icon'        => 'fas fa-bug',
        'description' => 'Emitted when a critter is logged in Critterpedia.',
        'wp_hook'     => '',
        'data_schema' => [ [ 'key' => 'critter_id', 'type' => 'string', 'description' => 'Critter ID' ] ],
      ],
      [
        'action_slug' => 'donate_critter',
        'title'       => 'Donated Critter to Museum',
        'category'    => 'Cozy & Villagers',
        'source'      => 'builtin',
        'icon'        => 'fas fa-landmark',
        'description' => 'Emitted when a critter is donated to the museum.',
        'wp_hook'     => '',
        'data_schema' => [ [ 'key' => 'critter_id', 'type' => 'string', 'description' => 'Critter ID' ] ],
      ],
    ];
  }

  /**
   * Native WordPress, WooCommerce, and COMPASS hooks supported by Goal Builder.
   *
   * @return array<int, array<string, string>>
   */
  public static function get_system_hooks(): array {
    return [
      [ 'value' => 'user_register', 'label' => 'User Registered (user_register)', 'description' => 'Fires when a new WordPress account is created' ],
      [ 'value' => 'wp_login', 'label' => 'User Logged In (wp_login)', 'description' => 'Fires on successful user sign-in' ],
      [ 'value' => 'woocommerce_payment_complete', 'label' => 'WooCommerce Payment Complete', 'description' => 'Fires when order payment clears' ],
      [ 'value' => 'woocommerce_order_status_completed', 'label' => 'WooCommerce Order Completed', 'description' => 'Fires when order status becomes completed' ],
      [ 'value' => 'xophz_compass_bazaar_pos_checkout_completed', 'label' => 'Bazaar POS Checkout Completed', 'description' => 'Fires when in-person POS checkout completes' ],
      [ 'value' => 'comment_post', 'label' => 'Comment Posted (comment_post)', 'description' => 'Fires when a logged-in member posts a comment' ],
      [ 'value' => 'wp_set_comment_status', 'label' => 'Comment Status Changed', 'description' => 'Fires when a comment is approved' ],
      [ 'value' => 'publish_post', 'label' => 'Post Published (publish_post)', 'description' => 'Fires when an author publishes a post' ],
      [ 'value' => 'xophz_compass_newsletter_subscribed', 'label' => 'Newsletter Subscribed', 'description' => 'Fires on COMPASS newsletter opt-in' ],
      [ 'value' => 'xophz_compass_sms_subscribed', 'label' => 'SMS Subscribed', 'description' => 'Fires on COMPASS SMS opt-in' ],
    ];
  }

  /**
   * Build the combined actions catalog: built-in system actions, saved custom actions,
   * newly discovered log slugs, system hooks, and registered stats.
   *
   * @return array<string, mixed>
   */
  public static function get_catalog(): array {
    $system_raw     = apply_filters( 'xophz_compass_register_actions', self::get_builtin_catalog() );
    $system_actions = is_array( $system_raw ) ? array_values( $system_raw ) : [];

    $known_slugs = [];
    foreach ( $system_actions as $item ) {
      $slug = (string) ( $item['action_slug'] ?? '' );
      if ( '' !== $slug ) {
        $known_slugs[ $slug ] = true;
      }
    }

    $custom_actions = self::load_custom_actions( $known_slugs );
    $discovered     = self::discover_logged_actions( $known_slugs );
    $stats          = self::load_registered_stats();

    return [
      'success'            => true,
      'system_actions'     => $system_actions,
      'custom_actions'     => $custom_actions,
      'discovered_actions' => $discovered,
      'hooks'              => self::get_system_hooks(),
      'stats'              => $stats,
    ];
  }

  private static function load_custom_actions( array &$known_slugs ): array {
    $posts = get_posts( [
      'post_type'      => 'xp_action',
      'posts_per_page' => -1,
      'post_status'    => [ 'publish', 'draft' ],
    ] );
    if ( ! is_array( $posts ) ) {
      return [];
    }
    $out = [];
    foreach ( $posts as $post ) {
      $slug = (string) get_post_meta( $post->ID, '_xp_action_slug', true );
      if ( '' === $slug && isset( $post->post_name ) ) {
        $slug = (string) $post->post_name;
      }
      if ( '' !== $slug ) {
        $known_slugs[ $slug ] = true;
      }
      $raw_schema = get_post_meta( $post->ID, '_xp_data_schema', true );
      $schema     = is_string( $raw_schema ) && '' !== $raw_schema ? json_decode( $raw_schema, true ) : [];
      $out[]      = [
        'id'          => (int) $post->ID,
        'title'       => (string) $post->post_title,
        'status'      => (string) $post->post_status,
        'action_slug' => $slug,
        'category'    => 'Custom Actions',
        'source'      => 'custom',
        'icon'        => (string) ( get_post_meta( $post->ID, '_xp_action_icon', true ) ?: 'fas fa-bolt' ),
        'data_schema' => is_array( $schema ) ? $schema : [],
      ];
    }
    return $out;
  }

  private static function discover_logged_actions( array $known_slugs ): array {
    $logs = get_posts( [
      'post_type'      => 'xp_log',
      'posts_per_page' => 100,
      'post_status'    => 'publish',
    ] );
    if ( ! is_array( $logs ) ) {
      return [];
    }
    $seen = [];
    $out  = [];
    foreach ( $logs as $log ) {
      $slug = trim( (string) get_post_meta( $log->ID, '_log_action_name', true ) );
      if ( '' === $slug || isset( $known_slugs[ $slug ] ) || isset( $seen[ $slug ] ) ) {
        continue;
      }
      if ( 0 === strpos( $slug, 'Purchased:' ) || 0 === strpos( $slug, 'Transaction:' ) || 0 === strpos( $slug, 'Simulate ' ) ) {
        continue;
      }
      $seen[ $slug ] = true;
      $label         = ucwords( str_replace( [ '_', '-' ], ' ', $slug ) );
      $out[]         = [
        'action_slug' => $slug,
        'title'       => $label,
        'category'    => 'Observed Logs',
        'source'      => 'discovered',
        'icon'        => 'fas fa-history',
        'description' => 'Discovered from historical xp_log entries on this site.',
        'wp_hook'     => '',
        'data_schema' => [],
      ];
    }
    return $out;
  }

  private static function load_registered_stats(): array {
    $raw = class_exists( 'Xophz_Compass_Xp_Registry' )
      ? Xophz_Compass_Xp_Registry::get_registered_stats()
      : [
        'xp' => [ 'slug' => 'xp', 'label' => 'Experience Points (XP)', 'behavior' => 'cumulative', 'default' => 0 ],
        'gp' => [ 'slug' => 'gp', 'label' => 'Gold Points (GP)', 'behavior' => 'currency', 'default' => 0 ],
        'ap' => [ 'slug' => 'ap', 'label' => 'Ability Points (AP)', 'behavior' => 'cumulative', 'default' => 0 ],
      ];

    $out = [];
    foreach ( $raw as $slug => $meta ) {
      $s     = (string) ( $meta['slug'] ?? $slug );
      $out[] = [
        'slug'     => $s,
        'label'    => (string) ( $meta['label'] ?? ucfirst( $s ) ),
        'behavior' => (string) ( $meta['behavior'] ?? 'cumulative' ),
      ];
    }
    $out[] = [
      'slug'     => 'active_ap',
      'label'    => 'Rolling Active AP (Windowed)',
      'behavior' => 'rolling',
    ];
    return $out;
  }
}
