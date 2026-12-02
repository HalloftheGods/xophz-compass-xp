<?php

/**
 * Pure configurable site action rule defaults, sanitization, rate-limit math,
 * and referral validation helpers for Xophz For the XP.
 *
 * Intentionally free of WordPress globals for isolated unit verification.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/triggers
 */

class Xophz_Compass_Xp_Action_Rules {

  const ALLOWED_FREQUENCIES = [
    'once_lifetime',
    'daily',
    'weekly',
    'monthly',
    'unlimited',
  ];

  /**
   * Canonical defaults for built-in site engagement and referral rules.
   *
   * @return array
   */
  public static function default_action_rules(): array {
    return [
      'account_register' => [
        'label'                  => 'Account Registration',
        'description'            => 'Welcome bonus when a customer creates an account online or at Bazaar POS.',
        'enabled'                => true,
        'xp'                     => 100,
        'gp'                     => 500,
        'ap'                     => 10,
        'frequency'              => 'once_lifetime',
        'max_per_period'         => 1,
        'min_order_minor'        => 0,
        'require_verified_owner' => false,
      ],
      'newsletter_signup' => [
        'label'                  => 'Newsletter Opt-In',
        'description'            => 'Reward when a customer subscribes to email marketing for the first time.',
        'enabled'                => true,
        'xp'                     => 150,
        'gp'                     => 500,
        'ap'                     => 20,
        'frequency'              => 'once_lifetime',
        'max_per_period'         => 1,
        'min_order_minor'        => 0,
        'require_verified_owner' => false,
      ],
      'sms_optin' => [
        'label'                  => 'SMS Opt-In',
        'description'            => 'Reward when a customer opts into SMS marketing for the first time.',
        'enabled'                => true,
        'xp'                     => 100,
        'gp'                     => 300,
        'ap'                     => 15,
        'frequency'              => 'once_lifetime',
        'max_per_period'         => 1,
        'min_order_minor'        => 0,
        'require_verified_owner' => false,
      ],
      'comment_approved' => [
        'label'                  => 'Approved Website Comment',
        'description'            => 'Reward when a customer comment is approved (clawed back if marked spam or trashed).',
        'enabled'                => true,
        'xp'                     => 25,
        'gp'                     => 50,
        'ap'                     => 5,
        'frequency'              => 'weekly',
        'max_per_period'         => 3,
        'min_order_minor'        => 0,
        'require_verified_owner' => false,
      ],
      'product_review_verified' => [
        'label'                  => 'Verified Product Review',
        'description'            => 'Reward once per product when a buyer leaves an approved WooCommerce review.',
        'enabled'                => true,
        'xp'                     => 50,
        'gp'                     => 250,
        'ap'                     => 10,
        'frequency'              => 'monthly',
        'max_per_period'         => 5,
        'min_order_minor'        => 0,
        'require_verified_owner' => true,
      ],
      'referral_referrer' => [
        'label'                  => 'Referral Bonus (Referrer)',
        'description'            => 'Reward paid to the referring member when their friend completes a qualifying first order.',
        'enabled'                => true,
        'xp'                     => 250,
        'gp'                     => 1000,
        'ap'                     => 50,
        'frequency'              => 'unlimited',
        'max_per_period'         => 0,
        'min_order_minor'        => 1000,
        'require_verified_owner' => false,
      ],
      'referral_referee' => [
        'label'                  => 'Referral Welcome (New Customer)',
        'description'            => 'Bonus awarded to a referred friend on their qualifying first order.',
        'enabled'                => true,
        'xp'                     => 100,
        'gp'                     => 500,
        'ap'                     => 25,
        'frequency'              => 'once_lifetime',
        'max_per_period'         => 1,
        'min_order_minor'        => 1000,
        'require_verified_owner' => false,
      ],
    ];
  }

  /**
   * Merge and sanitize incoming action rules against defaults and existing saved rules.
   *
   * @param array $raw
   * @param array $current
   * @return array
   */
  public static function sanitize_action_rules( array $raw, array $current = [] ): array {
    $defaults = self::default_action_rules();
    $keys     = array_unique( array_merge( array_keys( $defaults ), array_keys( $current ), array_keys( $raw ) ) );
    $clean    = [];

    foreach ( $keys as $slug ) {
      $safe_slug = self::sanitize_slug( (string) $slug );
      if ( '' === $safe_slug ) {
        continue;
      }

      $default_rule = $defaults[ $safe_slug ] ?? [
        'label'                  => ucwords( str_replace( '_', ' ', $safe_slug ) ),
        'description'            => '',
        'enabled'                => true,
        'xp'                     => 0,
        'gp'                     => 0,
        'ap'                     => 0,
        'frequency'              => 'once_lifetime',
        'max_per_period'         => 1,
        'min_order_minor'        => 0,
        'require_verified_owner' => false,
      ];

      $saved_rule = isset( $current[ $safe_slug ] ) && is_array( $current[ $safe_slug ] ) ? $current[ $safe_slug ] : [];
      $in_rule    = isset( $raw[ $slug ] ) && is_array( $raw[ $slug ] ) ? $raw[ $slug ] : [];
      $merged     = array_merge( $default_rule, $saved_rule, $in_rule );

      $frequency = (string) ( $merged['frequency'] ?? 'once_lifetime' );
      if ( ! in_array( $frequency, self::ALLOWED_FREQUENCIES, true ) ) {
        $frequency = 'once_lifetime';
      }

      $label = trim( (string) ( $merged['label'] ?? '' ) );
      if ( '' === $label ) {
        $label = (string) $default_rule['label'];
      }

      $clean[ $safe_slug ] = [
        'label'                  => $label,
        'description'            => trim( (string) ( $merged['description'] ?? '' ) ),
        'enabled'                => (bool) $merged['enabled'],
        'xp'                     => self::clamp_int( $merged['xp'] ?? 0, 0, 1000000 ),
        'gp'                     => self::clamp_int( $merged['gp'] ?? 0, 0, 10000000 ),
        'ap'                     => self::clamp_int( $merged['ap'] ?? 0, 0, 100000 ),
        'frequency'              => $frequency,
        'max_per_period'         => self::clamp_int( $merged['max_per_period'] ?? 1, 0, 10000 ),
        'min_order_minor'        => self::clamp_int( $merged['min_order_minor'] ?? 0, 0, 100000000 ),
        'require_verified_owner' => (bool) ( $merged['require_verified_owner'] ?? false ),
      ];
    }

    return $clean;
  }

  /**
   * Lookback window in seconds for a frequency cap.
   * Returns -1 for once_lifetime (all-time check) and 0 for unlimited (no window check).
   *
   * @param string $frequency
   * @return int
   */
  public static function period_window_seconds( string $frequency ): int {
    switch ( $frequency ) {
      case 'daily':
        return 86400;
      case 'weekly':
        return 7 * 86400;
      case 'monthly':
        return 30 * 86400;
      case 'once_lifetime':
        return -1;
      case 'unlimited':
      default:
        return 0;
    }
  }

  /**
   * Evaluate whether a user is still under the rule's frequency cap.
   *
   * @param array $rule
   * @param int   $existing_count Count of positive awards in the rule's active period.
   * @return bool
   */
  public static function can_award_within_cap( array $rule, int $existing_count ): bool {
    $is_enabled = ! empty( $rule['enabled'] );
    if ( ! $is_enabled ) {
      return false;
    }

    $has_reward = ( (int) ( $rule['xp'] ?? 0 ) + (int) ( $rule['gp'] ?? 0 ) + (int) ( $rule['ap'] ?? 0 ) ) > 0;
    if ( ! $has_reward ) {
      return false;
    }

    $frequency = (string) ( $rule['frequency'] ?? 'once_lifetime' );
    $max       = (int) ( $rule['max_per_period'] ?? 1 );

    if ( 'unlimited' === $frequency && $max <= 0 ) {
      return true;
    }

    if ( 'once_lifetime' === $frequency ) {
      $limit = max( 1, $max );
      return $existing_count < $limit;
    }

    if ( $max <= 0 ) {
      return true;
    }

    return $existing_count < $max;
  }

  /**
   * Normalize a referral code to uppercase alphanumeric (4-24 chars).
   *
   * @param string $raw
   * @return string
   */
  public static function normalize_referral_code( string $raw ): string {
    $clean = preg_replace( '/[^A-Z0-9]/', '', strtoupper( trim( $raw ) ) );
    if ( ! is_string( $clean ) || strlen( $clean ) < 4 ) {
      return '';
    }
    return substr( $clean, 0, 24 );
  }

  /**
   * Block self-referrals by user ID or normalized email address.
   *
   * @param int    $referrer_id
   * @param int    $referee_id
   * @param string $referrer_email
   * @param string $referee_email
   * @return bool
   */
  public static function is_self_referral(
    int $referrer_id,
    int $referee_id,
    string $referrer_email = '',
    string $referee_email = ''
  ): bool {
    if ( $referrer_id <= 0 || $referee_id <= 0 ) {
      return true;
    }
    if ( $referrer_id === $referee_id ) {
      return true;
    }

    $norm_a = strtolower( trim( $referrer_email ) );
    $norm_b = strtolower( trim( $referee_email ) );
    if ( '' !== $norm_a && '' !== $norm_b && $norm_a === $norm_b ) {
      return true;
    }

    return false;
  }

  private static function sanitize_slug( string $raw ): string {
    $clean = preg_replace( '/[^a-z0-9_]/', '', strtolower( trim( $raw ) ) );
    return is_string( $clean ) ? substr( $clean, 0, 48 ) : '';
  }

  private static function clamp_int( $value, int $min, int $max ): int {
    return max( $min, min( $max, (int) round( (float) $value ) ) );
  }
}
