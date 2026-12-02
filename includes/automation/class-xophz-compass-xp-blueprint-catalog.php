<?php

/**
 * Pure definitions for turnkey multi-vertical gamification blueprints.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/automation
 */

class Xophz_Compass_Xp_Blueprint_Catalog {

  /**
   * Return all starter blueprint definitions keyed by slug.
   *
   * @return array<string, array<string, mixed>>
   */
  public static function definitions(): array {
    return [
      'retail_loyalty'    => self::def_retail(),
      'family_chores'     => self::def_family(),
      'workplace_sales'   => self::def_workplace(),
      'fitness_community' => self::def_fitness(),
    ];
  }

  private static function def_retail(): array {
    return [
      'title'       => 'Retail & Bazaar VIP Loyalty',
      'category'    => 'Commerce',
      'icon'        => 'fas fa-store',
      'color'       => 'amber',
      'description' => 'Turn POS and WooCommerce checkouts plus verified reviews into monthly spending bonuses, badges, and VIP Superfan milestones.',
      'highlights'  => [ 'First Purchase Bonus', 'Monthly Big Spender ($250+)', 'Chained VIP Superfan Milestone' ],
      'actions'     => [
        [
          'title' => 'Bazaar POS Purchase', 'action_slug' => 'bazaar_pos_purchase', 'icon' => 'fas fa-cash-register',
          'data_schema' => [
            [ 'key' => 'total', 'type' => 'number', 'description' => 'Order total' ],
            [ 'key' => 'order_id', 'type' => 'number', 'description' => 'Order ID' ],
          ],
        ],
        [
          'title' => 'Verified Product Review', 'action_slug' => 'product_review', 'icon' => 'fas fa-star',
          'data_schema' => [ [ 'key' => 'product_id', 'type' => 'number', 'description' => 'Reviewed product ID' ] ],
        ],
      ],
      'badges'      => [
        [ 'ref' => 'first_order', 'title' => 'First Order', 'rarity' => 'common', 'color' => '#62c9ff', 'icon' => 'fad fa-bag-shopping', 'unlock_hint' => 'Complete your first order' ],
        [ 'ref' => 'verified_critic', 'title' => 'Verified Critic', 'rarity' => 'rare', 'color' => '#fbbf24', 'icon' => 'fad fa-star', 'unlock_hint' => 'Leave 3 verified product reviews' ],
        [ 'ref' => 'vip_superfan', 'title' => 'VIP Superfan', 'rarity' => 'legendary', 'color' => '#c084fc', 'icon' => 'fad fa-crown', 'unlock_hint' => 'Hit Monthly Big Spender + Verified Critic' ],
      ],
      'rewards'     => [
        [ 'title' => '$10 Store Merch Voucher', 'description' => 'Redeem GP for in-store or online merch credit.', 'gp_cost' => 5000, 'stock' => -1, 'category' => 'Vouchers', 'icon' => 'fad fa-ticket' ],
      ],
      'perks'       => [
        [ 'title' => 'VIP Free Shipping', 'description' => 'Free shipping while maintaining 50 AP in 30 days at Lv 2+.', 'ap_cost' => 50, 'window_days' => 30, 'min_level' => 2, 'hook_key' => 'vip_free_shipping', 'icon' => 'fad fa-truck-fast' ],
      ],
      'goals'       => [
        [
          'ref' => 'g_first_purchase', 'title' => 'First Purchase Bonus',
          'config' => [
            'frequency' => 'one_time', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'specific_event', 'action_slug' => 'bazaar_pos_purchase' ] ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 100, 'point_type' => 'xp' ],
              [ 'type' => 'points', 'amount' => 250, 'point_type' => 'gp' ],
              [ 'type' => 'badge_unlock', 'badge_ref' => 'first_order' ],
            ],
          ],
        ],
        [
          'ref' => 'g_big_spender', 'title' => 'Monthly Big Spender',
          'config' => [
            'frequency' => 'monthly', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'metric_threshold', 'action_slug' => 'bazaar_pos_purchase', 'metric_type' => 'sum', 'schema_key' => 'total', 'timeframe' => 'monthly', 'operator' => '>=', 'target' => 250 ] ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 25, 'point_type' => 'ap' ],
              [ 'type' => 'points', 'amount' => 500, 'point_type' => 'gp' ],
            ],
          ],
        ],
        [
          'ref' => 'g_vip_reviewer', 'title' => 'VIP Reviewer',
          'config' => [
            'frequency' => 'one_time', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'metric_threshold', 'action_slug' => 'product_review', 'metric_type' => 'count', 'timeframe' => 'lifetime', 'operator' => '>=', 'target' => 3 ] ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 150, 'point_type' => 'xp' ],
              [ 'type' => 'badge_unlock', 'badge_ref' => 'verified_critic' ],
            ],
          ],
        ],
        [
          'ref' => 'g_superfan', 'title' => 'VIP Superfan Milestone',
          'config' => [
            'frequency' => 'one_time', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'goals_completed', 'goal_refs' => [ 'g_big_spender', 'g_vip_reviewer' ], 'target_count' => 2 ] ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 500, 'point_type' => 'xp' ],
              [ 'type' => 'points', 'amount' => 1000, 'point_type' => 'gp' ],
              [ 'type' => 'badge_unlock', 'badge_ref' => 'vip_superfan' ],
            ],
          ],
        ],
      ],
    ];
  }

  private static function def_family(): array {
    return [
      'title'       => 'Family & Home Chores',
      'category'    => 'Household',
      'icon'        => 'fas fa-house-chimney-heart',
      'color'       => 'cyan',
      'description' => 'Daily check-ins, weekly resetting chore streaks, monthly time goals, and fun family privileges.',
      'highlights'  => [ 'Daily Check-In', 'Weekly Helper Hero (5/wk)', '100 Minutes Monthly Sum' ],
      'actions'     => [
        [
          'title' => 'Chore Completed', 'action_slug' => 'chore_completed', 'icon' => 'fas fa-broom',
          'data_schema' => [
            [ 'key' => 'minutes', 'type' => 'number', 'description' => 'Minutes spent' ],
            [ 'key' => 'room', 'type' => 'string', 'description' => 'Room or area' ],
          ],
        ],
      ],
      'badges'      => [
        [ 'ref' => 'home_mvp', 'title' => 'Home MVP', 'rarity' => 'epic', 'color' => '#38bdf8', 'icon' => 'fad fa-medal', 'unlock_hint' => 'Log 100 minutes of chores in a month' ],
      ],
      'rewards'     => [
        [ 'title' => '30 Min Extra Screen Time', 'description' => 'Redeem GP for bonus game or TV time.', 'gp_cost' => 300, 'stock' => -1, 'category' => 'Privileges', 'icon' => 'fad fa-gamepad' ],
        [ 'title' => 'Pick Friday Movie', 'description' => 'Choose the movie for family movie night.', 'gp_cost' => 500, 'stock' => -1, 'category' => 'Family', 'icon' => 'fad fa-film' ],
      ],
      'perks'       => [
        [ 'title' => 'Weekend Late Bedtime', 'description' => 'Stay up 45 min later when weekly AP >= 30.', 'ap_cost' => 30, 'window_days' => 7, 'min_level' => 1, 'hook_key' => 'late_bedtime', 'icon' => 'fad fa-moon-stars' ],
      ],
      'goals'       => [
        [
          'ref' => 'g_daily_chore', 'title' => 'Daily Chore Check-In',
          'config' => [
            'frequency' => 'daily', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'metric_threshold', 'action_slug' => 'chore_completed', 'metric_type' => 'count', 'timeframe' => 'daily', 'operator' => '>=', 'target' => 1 ] ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 25, 'point_type' => 'xp' ],
              [ 'type' => 'points', 'amount' => 50, 'point_type' => 'gp' ],
              [ 'type' => 'points', 'amount' => 5, 'point_type' => 'ap' ],
            ],
          ],
        ],
        [
          'ref' => 'g_weekly_helper', 'title' => 'Weekly Helper Hero',
          'config' => [
            'frequency' => 'weekly', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'metric_threshold', 'action_slug' => 'chore_completed', 'metric_type' => 'count', 'timeframe' => 'weekly', 'operator' => '>=', 'target' => 5 ] ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 150, 'point_type' => 'xp' ],
              [ 'type' => 'points', 'amount' => 200, 'point_type' => 'gp' ],
              [ 'type' => 'points', 'amount' => 15, 'point_type' => 'ap' ],
            ],
          ],
        ],
        [
          'ref' => 'g_monthly_minutes', 'title' => '100 Minutes of Helping',
          'config' => [
            'frequency' => 'monthly', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'metric_threshold', 'action_slug' => 'chore_completed', 'metric_type' => 'sum', 'schema_key' => 'minutes', 'timeframe' => 'monthly', 'operator' => '>=', 'target' => 100 ] ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 300, 'point_type' => 'gp' ],
              [ 'type' => 'badge_unlock', 'badge_ref' => 'home_mvp' ],
            ],
          ],
        ],
      ],
    ];
  }

  private static function def_workplace(): array {
    return [
      'title'       => 'Workplace & Sales Incentives',
      'category'    => 'Corporate',
      'icon'        => 'fas fa-briefcase',
      'color'       => 'purple',
      'description' => 'Combine WordPress onboarding hooks, webhook-fired deals/PRs, custom kudos stats, and quota bonuses.',
      'highlights'  => [ 'Welcome Onboard (user_register)', 'Monthly Closer ($10k Deal Sum)', 'Team Culture Champion' ],
      'actions'     => [
        [
          'title' => 'Deal Closed', 'action_slug' => 'deal_closed', 'icon' => 'fas fa-handshake',
          'data_schema' => [
            [ 'key' => 'deal_value', 'type' => 'number', 'description' => 'Deal value in USD' ],
            [ 'key' => 'tier', 'type' => 'string', 'description' => 'Customer tier (smb/enterprise)' ],
          ],
        ],
        [ 'title' => 'PR Merged', 'action_slug' => 'pr_merged', 'icon' => 'fas fa-code-branch', 'data_schema' => [ [ 'key' => 'repo', 'type' => 'string', 'description' => 'Repository name' ] ] ],
        [ 'title' => 'Kudos Received', 'action_slug' => 'kudos_received', 'icon' => 'fas fa-hands-clapping', 'data_schema' => [ [ 'key' => 'from', 'type' => 'string', 'description' => 'Sender username' ] ] ],
      ],
      'badges'      => [
        [ 'ref' => 'shipper', 'title' => 'Shipper', 'rarity' => 'rare', 'color' => '#a78bfa', 'icon' => 'fad fa-rocket', 'unlock_hint' => 'Merge your first pull request' ],
        [ 'ref' => 'quota_crusher', 'title' => 'Quota Crusher', 'rarity' => 'legendary', 'color' => '#f59e0b', 'icon' => 'fad fa-trophy', 'unlock_hint' => 'Close $10,000+ in a month at Lv 2+' ],
      ],
      'rewards'     => [
        [ 'title' => 'Team Coffee Gift Card', 'description' => 'Redeem GP for a $10 cafe voucher.', 'gp_cost' => 1000, 'stock' => -1, 'category' => 'Perks', 'icon' => 'fad fa-mug-hot' ],
        [ 'title' => 'Half-Day PTO Pass', 'description' => 'Exchange GP for a half day off.', 'gp_cost' => 5000, 'stock' => -1, 'category' => 'Time Off', 'icon' => 'fad fa-umbrella-beach' ],
      ],
      'perks'       => [
        [ 'title' => 'Priority Support Queue', 'description' => 'Unlocked at Lv 3 with 40 rolling AP.', 'ap_cost' => 40, 'window_days' => 30, 'min_level' => 3, 'hook_key' => 'priority_queue', 'icon' => 'fad fa-bolt' ],
      ],
      'goals'       => [
        [
          'ref' => 'g_welcome', 'title' => 'Welcome Onboard',
          'config' => [
            'frequency' => 'one_time', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'wp_hook', 'hook_name' => 'user_register' ] ],
            'outcomes' => [ [ 'type' => 'points', 'amount' => 100, 'point_type' => 'xp' ] ],
          ],
        ],
        [
          'ref' => 'g_first_ship', 'title' => 'First Ship',
          'config' => [
            'frequency' => 'one_time', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'specific_event', 'action_slug' => 'pr_merged' ] ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 150, 'point_type' => 'xp' ],
              [ 'type' => 'badge_unlock', 'badge_ref' => 'shipper' ],
            ],
          ],
        ],
        [
          'ref' => 'g_closer', 'title' => 'Monthly Closer',
          'config' => [
            'frequency' => 'monthly', 'match_mode' => 'all',
            'requirements' => [
              [ 'rule' => 'metric_threshold', 'action_slug' => 'deal_closed', 'metric_type' => 'sum', 'schema_key' => 'deal_value', 'timeframe' => 'monthly', 'operator' => '>=', 'target' => 10000 ],
              [ 'rule' => 'xp_level', 'operator' => '>=', 'target' => 2 ],
            ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 1000, 'point_type' => 'gp' ],
              [ 'type' => 'badge_unlock', 'badge_ref' => 'quota_crusher' ],
            ],
          ],
        ],
        [
          'ref' => 'g_kudos', 'title' => 'Team Culture Champion',
          'config' => [
            'frequency' => 'weekly', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'metric_threshold', 'action_slug' => 'kudos_received', 'metric_type' => 'count', 'timeframe' => 'weekly', 'operator' => '>=', 'target' => 5 ] ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 5, 'point_type' => 'kudos_score' ],
              [ 'type' => 'points', 'amount' => 20, 'point_type' => 'ap' ],
            ],
          ],
        ],
      ],
    ];
  }

  private static function def_fitness(): array {
    return [
      'title'       => 'Fitness & Community Hosting',
      'category'    => 'Wellness & Community',
      'icon'        => 'fas fa-heart-pulse',
      'color'       => 'pink',
      'description' => 'Track single-day step thresholds, monthly cumulative step goals, and pre-existing community host events.',
      'highlights'  => [ '10k Step Day (Single Check)', '100k Monthly Walker', 'Community Host (dal_hosted_flight)' ],
      'actions'     => [
        [ 'title' => 'Log Steps', 'action_slug' => 'log_steps', 'icon' => 'fas fa-shoe-prints', 'data_schema' => [ [ 'key' => 'steps', 'type' => 'number', 'description' => 'Step count' ] ] ],
        [ 'title' => 'DAL Flight Hosted', 'action_slug' => 'dal_hosted_flight', 'icon' => 'fas fa-plane-departure', 'data_schema' => [] ],
      ],
      'badges'      => [
        [ 'ref' => 'marathoner', 'title' => 'Marathoner', 'rarity' => 'epic', 'color' => '#34d399', 'icon' => 'fad fa-person-running', 'unlock_hint' => 'Reach 100,000 monthly steps' ],
        [ 'ref' => 'flight_captain', 'title' => 'Flight Captain', 'rarity' => 'rare', 'color' => '#60a5fa', 'icon' => 'fad fa-plane', 'unlock_hint' => 'Host 3 community flights' ],
      ],
      'rewards'     => [
        [ 'title' => 'Community Merch Tee', 'description' => 'Official limited-edition community shirt.', 'gp_cost' => 1500, 'stock' => 25, 'category' => 'Merch', 'icon' => 'fad fa-shirt' ],
      ],
      'perks'       => [
        [ 'title' => 'VIP Community Lounge', 'description' => 'Access lounge rooms with 35 AP in 30 days.', 'ap_cost' => 35, 'window_days' => 30, 'min_level' => 1, 'hook_key' => 'vip_lounge', 'icon' => 'fad fa-sparkles' ],
      ],
      'goals'       => [
        [
          'ref' => 'g_10k_day', 'title' => '10k Step Day',
          'config' => [
            'frequency' => 'daily', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'metric_threshold', 'action_slug' => 'log_steps', 'metric_type' => 'single', 'schema_key' => 'steps', 'timeframe' => 'daily', 'operator' => '>=', 'target' => 10000 ] ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 100, 'point_type' => 'xp' ],
              [ 'type' => 'points', 'amount' => 10, 'point_type' => 'ap' ],
            ],
          ],
        ],
        [
          'ref' => 'g_100k_month', 'title' => '100k Monthly Walker',
          'config' => [
            'frequency' => 'monthly', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'metric_threshold', 'action_slug' => 'log_steps', 'metric_type' => 'sum', 'schema_key' => 'steps', 'timeframe' => 'monthly', 'operator' => '>=', 'target' => 100000 ] ],
            'outcomes' => [ [ 'type' => 'badge_unlock', 'badge_ref' => 'marathoner' ] ],
          ],
        ],
        [
          'ref' => 'g_host', 'title' => 'Community Host',
          'config' => [
            'frequency' => 'one_time', 'match_mode' => 'all',
            'requirements' => [ [ 'rule' => 'metric_threshold', 'action_slug' => 'dal_hosted_flight', 'metric_type' => 'count', 'timeframe' => 'lifetime', 'operator' => '>=', 'target' => 3 ] ],
            'outcomes' => [
              [ 'type' => 'points', 'amount' => 250, 'point_type' => 'gp' ],
              [ 'type' => 'badge_unlock', 'badge_ref' => 'flight_captain' ],
            ],
          ],
        ],
      ],
    ];
  }
}
