<?php

/**
 * Pure commerce reward and refund clawback math for Xophz For the XP.
 *
 * Intentionally free of WordPress globals so every formula and dual-gate boost
 * rule can be verified in isolation.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/commerce
 */

class Xophz_Compass_Xp_Commerce_Math {

  const DEFAULT_GP_PER_CENT           = 1;
  const DEFAULT_BASE_CASHBACK_PERCENT = 2.0;
  const DEFAULT_XP_PER_DOLLAR         = 10;
  const DEFAULT_AP_PER_DOLLAR         = 1;
  const DEFAULT_AP_WINDOW_DAYS        = 30;
  const DEFAULT_MIN_GP_TO_REDEEM      = 5000;
  const DEFAULT_MAX_REDEEM_PERCENT    = 100.0;

  /**
   * Canonical defaults for commerce loyalty settings.
   *
   * @return array
   */
  public static function default_commerce_settings(): array {
    return [
      'enabled'                  => true,
      'allow_standard_customers' => true,
      'trigger_on_status'        => 'completed',
      'gp_per_cent'              => self::DEFAULT_GP_PER_CENT,
      'base_cashback_percent'    => self::DEFAULT_BASE_CASHBACK_PERCENT,
      'xp_per_dollar'            => self::DEFAULT_XP_PER_DOLLAR,
      'ap_per_dollar'            => self::DEFAULT_AP_PER_DOLLAR,
      'include_tax'              => false,
      'include_shipping'         => false,
      'clawback_on_refund'       => true,
      'clawback_on_cancel'       => true,
      'ap_boost_window_days'     => self::DEFAULT_AP_WINDOW_DAYS,
      'redemption_enabled'       => true,
      'min_gp_to_redeem'         => self::DEFAULT_MIN_GP_TO_REDEEM,
      'max_order_redemption_percent' => self::DEFAULT_MAX_REDEEM_PERCENT,
      'boost_tiers'              => [
        [
          'label'            => 'Bronze Boost',
          'min_level'        => 3,
          'min_ap'           => 50,
          'cashback_percent' => 3.0,
        ],
        [
          'label'            => 'Silver Boost',
          'min_level'        => 5,
          'min_ap'           => 100,
          'cashback_percent' => 4.0,
        ],
        [
          'label'            => 'Gold Boost',
          'min_level'        => 10,
          'min_ap'           => 150,
          'cashback_percent' => 5.0,
        ],
      ],
    ];
  }

  /**
   * Merge and sanitize incoming commerce settings against defaults and current values.
   *
   * @param array $raw     Incoming payload.
   * @param array $current Existing saved commerce settings.
   * @return array
   */
  public static function sanitize_commerce_settings( array $raw, array $current = [] ): array {
    $defaults = self::default_commerce_settings();
    $base     = array_merge( $defaults, $current );
    $merged   = array_merge( $base, $raw );

    $trigger_status = (string) ( $merged['trigger_on_status'] ?? 'completed' );
    if ( ! in_array( $trigger_status, [ 'completed', 'paid' ], true ) ) {
      $trigger_status = 'completed';
    }

    $base_cashback = self::clamp_float( $merged['base_cashback_percent'] ?? self::DEFAULT_BASE_CASHBACK_PERCENT, 0.1, 50.0 );
    $gp_per_cent   = self::clamp_int( $merged['gp_per_cent'] ?? self::DEFAULT_GP_PER_CENT, 1, 1000 );
    $xp_per_dollar = self::clamp_int( $merged['xp_per_dollar'] ?? self::DEFAULT_XP_PER_DOLLAR, 0, 10000 );
    $ap_per_dollar = self::clamp_int( $merged['ap_per_dollar'] ?? self::DEFAULT_AP_PER_DOLLAR, 0, 1000 );
    $window_days   = self::clamp_int( $merged['ap_boost_window_days'] ?? self::DEFAULT_AP_WINDOW_DAYS, 1, 365 );
    $min_gp_redeem = self::clamp_int( $merged['min_gp_to_redeem'] ?? self::DEFAULT_MIN_GP_TO_REDEEM, 0, 10000000 );
    $max_redeem_pc = self::clamp_float( $merged['max_order_redemption_percent'] ?? self::DEFAULT_MAX_REDEEM_PERCENT, 1.0, 100.0 );

    $raw_tiers = isset( $raw['boost_tiers'] ) && is_array( $raw['boost_tiers'] )
      ? $raw['boost_tiers']
      : ( isset( $base['boost_tiers'] ) && is_array( $base['boost_tiers'] ) ? $base['boost_tiers'] : $defaults['boost_tiers'] );

    $clean_tiers = self::sanitize_boost_tiers( $raw_tiers, $base_cashback );

    return [
      'enabled'                  => (bool) $merged['enabled'],
      'allow_standard_customers' => (bool) $merged['allow_standard_customers'],
      'trigger_on_status'        => $trigger_status,
      'gp_per_cent'              => $gp_per_cent,
      'base_cashback_percent'    => $base_cashback,
      'xp_per_dollar'            => $xp_per_dollar,
      'ap_per_dollar'            => $ap_per_dollar,
      'include_tax'              => (bool) $merged['include_tax'],
      'include_shipping'         => (bool) $merged['include_shipping'],
      'clawback_on_refund'       => (bool) $merged['clawback_on_refund'],
      'clawback_on_cancel'       => (bool) $merged['clawback_on_cancel'],
      'ap_boost_window_days'         => $window_days,
      'redemption_enabled'           => (bool) ( $merged['redemption_enabled'] ?? true ),
      'min_gp_to_redeem'             => $min_gp_redeem,
      'max_order_redemption_percent' => $max_redeem_pc,
      'boost_tiers'                  => $clean_tiers,
    ];
  }

  /**
   * Sanitize and sort boost tiers ascending by cashback_percent.
   *
   * @param array $raw_tiers
   * @param float $base_cashback
   * @return array
   */
  public static function sanitize_boost_tiers( array $raw_tiers, float $base_cashback ): array {
    $tiers = [];
    foreach ( $raw_tiers as $tier ) {
      if ( ! is_array( $tier ) ) {
        continue;
      }
      $label = trim( (string) ( $tier['label'] ?? '' ) );
      if ( '' === $label ) {
        $label = 'Boost Tier';
      }
      $percent = self::clamp_float( $tier['cashback_percent'] ?? $base_cashback, $base_cashback, 50.0 );
      $tiers[] = [
        'label'            => $label,
        'min_level'        => self::clamp_int( $tier['min_level'] ?? 1, 1, 1000 ),
        'min_ap'           => self::clamp_int( $tier['min_ap'] ?? 0, 0, 1000000 ),
        'cashback_percent' => $percent,
      ];
    }

    usort( $tiers, static function ( array $a, array $b ): int {
      if ( $a['cashback_percent'] !== $b['cashback_percent'] ) {
        return $a['cashback_percent'] <=> $b['cashback_percent'];
      }
      if ( $a['min_level'] !== $b['min_level'] ) {
        return $a['min_level'] <=> $b['min_level'];
      }
      return $a['min_ap'] <=> $b['min_ap'];
    } );

    return $tiers;
  }

  /**
   * How many GP equal $1.00 (100 cents) of store credit at the configured base rate.
   * Example: 1 GP/cent and 2.0% base => 100 GP/$1 / 0.02 = 5,000 GP per $1.00 credit.
   *
   * @param array $settings
   * @return int
   */
  public static function gp_per_dollar_credit( array $settings ): int {
    $clean        = self::sanitize_commerce_settings( $settings );
    $gp_per_dollar = $clean['gp_per_cent'] * 100;
    $rate_fraction = $clean['base_cashback_percent'] / 100.0;
    return max( 1, (int) round( $gp_per_dollar / $rate_fraction ) );
  }

  /**
   * Estimated store credit value in minor units (cents) for a given GP balance.
   *
   * @param int   $gp_balance
   * @param array $settings
   * @return int
   */
  public static function gp_to_credit_minor( int $gp_balance, array $settings ): int {
    if ( $gp_balance <= 0 ) {
      return 0;
    }
    $gp_per_dollar = self::gp_per_dollar_credit( $settings );
    return (int) floor( ( $gp_balance * 100 ) / $gp_per_dollar );
  }

  /**
   * Resolve the highest cashback boost tier where BOTH min_level and min_ap are met.
   *
   * @param int   $level     Permanent player XP level.
   * @param float $active_ap Rolling-window AP total.
   * @param array $settings  Commerce settings.
   * @return array
   */
  public static function resolve_boost_tier( int $level, float $active_ap, array $settings ): array {
    $clean         = self::sanitize_commerce_settings( $settings );
    $base_percent  = $clean['base_cashback_percent'];
    $safe_level    = max( 1, $level );
    $safe_ap       = max( 0.0, $active_ap );

    $active_tier = [
      'label'            => 'Base',
      'min_level'        => 1,
      'min_ap'           => 0,
      'cashback_percent' => $base_percent,
      'multiplier'       => 1.0,
    ];
    $next_tier = null;

    foreach ( $clean['boost_tiers'] as $tier ) {
      $meets_level = $safe_level >= (int) $tier['min_level'];
      $meets_ap    = $safe_ap >= (float) $tier['min_ap'];
      $is_qualified = $meets_level && $meets_ap;

      if ( $is_qualified && (float) $tier['cashback_percent'] >= (float) $active_tier['cashback_percent'] ) {
        $active_tier = [
          'label'            => (string) $tier['label'],
          'min_level'        => (int) $tier['min_level'],
          'min_ap'           => (int) $tier['min_ap'],
          'cashback_percent' => (float) $tier['cashback_percent'],
          'multiplier'       => round( (float) $tier['cashback_percent'] / $base_percent, 4 ),
        ];
        continue;
      }

      if ( null === $next_tier && ! $is_qualified ) {
        $next_tier = [
          'label'            => (string) $tier['label'],
          'min_level'        => (int) $tier['min_level'],
          'min_ap'           => (int) $tier['min_ap'],
          'cashback_percent' => (float) $tier['cashback_percent'],
          'level_needed'     => max( 0, (int) $tier['min_level'] - $safe_level ),
          'ap_needed'        => max( 0, (int) ceil( (float) $tier['min_ap'] - $safe_ap ) ),
        ];
      }
    }

    $active_tier['next_tier'] = $next_tier;
    return $active_tier;
  }

  /**
   * Calculate exact integer GP, XP, and AP rewards for an order's eligible minor units (cents).
   *
   * @param int   $eligible_minor Merchandise subtotal minus discounts (and minus GP credit), in cents.
   * @param int   $level          Player's current XP level before the order.
   * @param float $active_ap      Player's rolling-window AP before the order.
   * @param array $settings       Commerce settings.
   * @return array
   */
  public static function calculate_order_rewards( int $eligible_minor, int $level, float $active_ap, array $settings ): array {
    $clean = self::sanitize_commerce_settings( $settings );
    $tier  = self::resolve_boost_tier( $level, $active_ap, $clean );

    if ( $eligible_minor <= 0 ) {
      return [
        'eligible_minor'   => 0,
        'gp'               => 0,
        'xp'               => 0,
        'ap'               => 0,
        'cashback_percent' => $tier['cashback_percent'],
        'multiplier'       => $tier['multiplier'],
        'tier_label'       => $tier['label'],
        'gp_value_minor'   => 0,
      ];
    }

    $gp = (int) round( $eligible_minor * $clean['gp_per_cent'] * $tier['multiplier'] );
    $xp = (int) floor( ( $eligible_minor * $clean['xp_per_dollar'] ) / 100 );
    $ap = (int) floor( ( $eligible_minor * $clean['ap_per_dollar'] ) / 100 );

    return [
      'eligible_minor'   => $eligible_minor,
      'gp'               => max( 0, $gp ),
      'xp'               => max( 0, $xp ),
      'ap'               => max( 0, $ap ),
      'cashback_percent' => $tier['cashback_percent'],
      'multiplier'       => $tier['multiplier'],
      'tier_label'       => $tier['label'],
      'gp_value_minor'   => self::gp_to_credit_minor( $gp, $clean ),
    ];
  }

  /**
   * Calculate proportional clawback for a partial or full refund, capped so cumulative
   * clawbacks across multiple refunds never exceed the original order award.
   *
   * @param int   $refund_minor            Eligible refunded amount in cents (positive integer).
   * @param int   $original_eligible_minor Original eligible order amount in cents.
   * @param array $original_award          ['gp' => int, 'xp' => int, 'ap' => int].
   * @param array $already_clawed          ['gp' => int, 'xp' => int, 'ap' => int] (positive magnitudes).
   * @return array                         ['gp' => int, 'xp' => int, 'ap' => int, 'ratio' => float]
   */
  public static function calculate_refund_clawback(
    int $refund_minor,
    int $original_eligible_minor,
    array $original_award,
    array $already_clawed = []
  ): array {
    $remaining = self::calculate_remaining_clawback( $original_award, $already_clawed );

    $has_refund_amount = $refund_minor > 0 && $original_eligible_minor > 0;
    $has_remaining     = ( $remaining['gp'] + $remaining['xp'] + $remaining['ap'] ) > 0;
    if ( ! $has_refund_amount || ! $has_remaining ) {
      return [ 'gp' => 0, 'xp' => 0, 'ap' => 0, 'ratio' => 0.0 ];
    }

    $ratio = min( 1.0, $refund_minor / $original_eligible_minor );
    if ( $ratio >= 1.0 ) {
      return [
        'gp'    => $remaining['gp'],
        'xp'    => $remaining['xp'],
        'ap'    => $remaining['ap'],
        'ratio' => 1.0,
      ];
    }

    $orig_gp = max( 0, (int) ( $original_award['gp'] ?? 0 ) );
    $orig_xp = max( 0, (int) ( $original_award['xp'] ?? 0 ) );
    $orig_ap = max( 0, (int) ( $original_award['ap'] ?? 0 ) );

    return [
      'gp'    => min( $remaining['gp'], (int) round( $orig_gp * $ratio ) ),
      'xp'    => min( $remaining['xp'], (int) round( $orig_xp * $ratio ) ),
      'ap'    => min( $remaining['ap'], (int) round( $orig_ap * $ratio ) ),
      'ratio' => round( $ratio, 6 ),
    ];
  }

  /**
   * Compute remaining un-clawed-back award balances for an order (used for cancellations).
   *
   * @param array $original_award ['gp' => int, 'xp' => int, 'ap' => int].
   * @param array $already_clawed ['gp' => int, 'xp' => int, 'ap' => int] (positive magnitudes).
   * @return array
   */
  public static function calculate_remaining_clawback( array $original_award, array $already_clawed = [] ): array {
    $orig_gp = max( 0, (int) ( $original_award['gp'] ?? 0 ) );
    $orig_xp = max( 0, (int) ( $original_award['xp'] ?? 0 ) );
    $orig_ap = max( 0, (int) ( $original_award['ap'] ?? 0 ) );

    $claw_gp = max( 0, (int) ( $already_clawed['gp'] ?? 0 ) );
    $claw_xp = max( 0, (int) ( $already_clawed['xp'] ?? 0 ) );
    $claw_ap = max( 0, (int) ( $already_clawed['ap'] ?? 0 ) );

    return [
      'gp' => max( 0, $orig_gp - $claw_gp ),
      'xp' => max( 0, $orig_xp - $claw_xp ),
      'ap' => max( 0, $orig_ap - $claw_ap ),
    ];
  }

  /**
   * Calculate exact cent-aligned GP redemption quote for an order subtotal.
   * Never charges fractional leftover GP that does not yield a full cent of credit.
   *
   * @param int      $gp_balance           Customer's current GP balance (may be negative if in debt).
   * @param int      $order_subtotal_minor Order subtotal in integer cents.
   * @param int|null $requested_gp         Optional GP requested (null = max eligible).
   * @param array    $settings             Commerce settings.
   * @return array
   */
  public static function calculate_redemption_quote(
    int $gp_balance,
    int $order_subtotal_minor,
    ?int $requested_gp,
    array $settings
  ): array {
    $clean         = self::sanitize_commerce_settings( $settings );
    $gp_per_dollar = self::gp_per_dollar_credit( $clean );
    $available_gp  = max( 0, $gp_balance );
    $min_gp        = (int) $clean['min_gp_to_redeem'];
    $max_percent   = (float) $clean['max_order_redemption_percent'];

    $base_result = [
      'can_redeem'           => false,
      'reason'               => 'ok',
      'available_gp'         => $available_gp,
      'gp_per_dollar_credit' => $gp_per_dollar,
      'min_gp_to_redeem'     => $min_gp,
      'max_credit_minor'     => 0,
      'max_redeemable_gp'    => 0,
      'gp_to_spend'          => 0,
      'credit_minor'         => 0,
    ];

    if ( empty( $clean['redemption_enabled'] ) ) {
      $base_result['reason'] = 'redemption_disabled';
      return $base_result;
    }

    if ( $order_subtotal_minor <= 0 ) {
      $base_result['reason'] = 'zero_order_subtotal';
      return $base_result;
    }

    if ( $available_gp <= 0 || $available_gp < $min_gp ) {
      $base_result['reason'] = 'insufficient_gp';
      return $base_result;
    }

    $order_cap_minor  = (int) floor( $order_subtotal_minor * ( $max_percent / 100.0 ) );
    $balance_minor    = self::gp_to_credit_minor( $available_gp, $clean );
    $max_credit_minor = max( 0, min( $order_cap_minor, $balance_minor ) );

    if ( $max_credit_minor <= 0 ) {
      $base_result['reason'] = 'credit_below_one_cent';
      return $base_result;
    }

    $max_redeemable_gp = min( $available_gp, (int) ceil( ( $max_credit_minor * $gp_per_dollar ) / 100 ) );
    $target_gp         = null === $requested_gp ? $max_redeemable_gp : max( 0, min( $max_redeemable_gp, $requested_gp ) );

    if ( $target_gp < $min_gp ) {
      $base_result['max_credit_minor']  = $max_credit_minor;
      $base_result['max_redeemable_gp'] = $max_redeemable_gp;
      $base_result['reason']            = 'below_minimum_gp';
      return $base_result;
    }

    $credit_minor = min( $max_credit_minor, self::gp_to_credit_minor( $target_gp, $clean ) );
    if ( $credit_minor <= 0 ) {
      $base_result['max_credit_minor']  = $max_credit_minor;
      $base_result['max_redeemable_gp'] = $max_redeemable_gp;
      $base_result['reason']            = 'credit_below_one_cent';
      return $base_result;
    }

    // Exact GP needed for credit_minor cents so leftover GP is never burned
    $exact_gp_to_spend = min( $available_gp, (int) ceil( ( $credit_minor * $gp_per_dollar ) / 100 ) );

    return [
      'can_redeem'           => true,
      'reason'               => 'ok',
      'available_gp'         => $available_gp,
      'gp_per_dollar_credit' => $gp_per_dollar,
      'min_gp_to_redeem'     => $min_gp,
      'max_credit_minor'     => $max_credit_minor,
      'max_redeemable_gp'    => $max_redeemable_gp,
      'gp_to_spend'          => $exact_gp_to_spend,
      'credit_minor'         => $credit_minor,
    ];
  }

  /**
   * Calculate proportional GP restoration when a redeemed order is refunded,
   * capped so cumulative restorations never exceed original GP spent.
   *
   * @param int $refund_minor
   * @param int $original_order_total_minor
   * @param int $original_gp_spent
   * @param int $already_restored_gp
   * @return int
   */
  public static function calculate_redemption_restore(
    int $refund_minor,
    int $original_order_total_minor,
    int $original_gp_spent,
    int $already_restored_gp = 0
  ): int {
    $remaining = max( 0, $original_gp_spent - max( 0, $already_restored_gp ) );
    if ( $remaining <= 0 || $refund_minor <= 0 ) {
      return 0;
    }
    if ( $original_order_total_minor <= 0 || $refund_minor >= $original_order_total_minor ) {
      return $remaining;
    }
    $ratio = min( 1.0, $refund_minor / $original_order_total_minor );
    return min( $remaining, (int) round( $original_gp_spent * $ratio ) );
  }

  private static function clamp_int( $value, int $min, int $max ): int {
    return max( $min, min( $max, (int) round( (float) $value ) ) );
  }

  private static function clamp_float( $value, float $min, float $max ): float {
    return round( max( $min, min( $max, (float) $value ) ), 2 );
  }
}
