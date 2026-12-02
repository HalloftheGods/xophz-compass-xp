<?php

/**
 * Pure sanitization and validation rules for the XP Gamification OS catalog:
 * Tasks (xp_achievement), Reward Shop items (xp_accessory), Perks/Abilities
 * (xp_ability), Milestone Badges (xp_badge), and audited member adjustments.
 *
 * Intentionally free of WordPress globals for isolated unit verification.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/catalog
 */

class Xophz_Compass_Xp_Catalog_Rules {

  const REPEAT_OPTIONS = [ 'once', 'daily', 'weekly', 'monthly', 'anytime' ];
  const BADGE_RARITIES = [ 'common', 'rare', 'epic', 'legendary' ];
  const BADGE_COLORS   = [ 'cyan', 'amber', 'purple', 'pink', 'success', 'info', 'warning', 'error' ];

  /**
   * Sanitize a Task / Achievement payload.
   *
   * @param array $raw
   * @return array
   */
  public static function sanitize_task( array $raw ): array {
    $repeat = strtolower( trim( (string) ( $raw['repeat_every'] ?? 'anytime' ) ) );
    if ( ! in_array( $repeat, self::REPEAT_OPTIONS, true ) ) {
      $repeat = 'anytime';
    }

    return [
      'title'          => self::clean_text( (string) ( $raw['title'] ?? '' ), 120 ),
      'description'    => self::clean_text( (string) ( $raw['description'] ?? '' ), 1000 ),
      'xp'             => self::clamp_int( $raw['xp'] ?? 0, 0, 1000000 ),
      'gp'             => self::clamp_int( $raw['gp'] ?? 0, 0, 10000000 ),
      'ap'             => self::clamp_int( $raw['ap'] ?? 0, 0, 100000 ),
      'custom_rewards' => self::sanitize_custom_rewards( $raw['custom_rewards'] ?? [] ),
      'repeat_every'   => $repeat,
      'repeat_count'   => self::clamp_int( $raw['repeat_count'] ?? 1, 1, 1000 ),
      'category'       => self::clean_text( (string) ( $raw['category'] ?? 'General' ), 60 ) ?: 'General',
      'icon'           => self::clean_icon( (string) ( $raw['icon'] ?? '' ), 'fad fa-check-circle' ),
      'active'         => array_key_exists( 'active', $raw ) ? (bool) $raw['active'] : true,
    ];
  }

  /**
   * Sanitize a Reward Shop item (xp_accessory) payload.
   *
   * @param array $raw
   * @return array
   */
  public static function sanitize_reward( array $raw ): array {
    $stock = isset( $raw['stock'] ) && '' !== $raw['stock'] && null !== $raw['stock']
      ? self::clamp_int( $raw['stock'], -1, 1000000 )
      : -1;

    return [
      'title'       => self::clean_text( (string) ( $raw['title'] ?? '' ), 120 ),
      'description' => self::clean_text( (string) ( $raw['description'] ?? '' ), 1000 ),
      'gp_cost'     => self::clamp_int( $raw['gp_cost'] ?? 100, 0, 10000000 ),
      'min_ap'      => self::clamp_int( $raw['min_ap'] ?? 0, 0, 100000 ),
      'stock'       => $stock,
      'category'    => self::clean_text( (string) ( $raw['category'] ?? 'Rewards' ), 60 ) ?: 'Rewards',
      'icon'        => self::clean_icon( (string) ( $raw['icon'] ?? '' ), 'fad fa-gift' ),
      'active'      => array_key_exists( 'active', $raw ) ? (bool) $raw['active'] : true,
    ];
  }

  /**
   * Sanitize a Perk / Ability (xp_ability) payload.
   *
   * @param array $raw
   * @return array
   */
  public static function sanitize_perk( array $raw ): array {
    $hook_key = preg_replace( '/[^a-z0-9_-]/', '', strtolower( trim( (string) ( $raw['hook_key'] ?? '' ) ) ) );

    return [
      'title'       => self::clean_text( (string) ( $raw['title'] ?? '' ), 120 ),
      'description' => self::clean_text( (string) ( $raw['description'] ?? '' ), 1000 ),
      'ap_cost'     => self::clamp_int( $raw['ap_cost'] ?? 10, 0, 100000 ),
      'window_days' => self::clamp_int( $raw['window_days'] ?? 30, 1, 365 ),
      'min_level'   => self::clamp_int( $raw['min_level'] ?? 1, 1, 1000 ),
      'hook_key'    => is_string( $hook_key ) ? substr( $hook_key, 0, 64 ) : '',
      'icon'        => self::clean_icon( (string) ( $raw['icon'] ?? '' ), 'fad fa-bolt' ),
      'active'      => array_key_exists( 'active', $raw ) ? (bool) $raw['active'] : true,
    ];
  }

  /**
   * Sanitize a Milestone Badge (xp_badge) payload.
   *
   * @param array $raw
   * @return array
   */
  public static function sanitize_badge( array $raw ): array {
    $rarity = strtolower( trim( (string) ( $raw['rarity'] ?? 'common' ) ) );
    if ( ! in_array( $rarity, self::BADGE_RARITIES, true ) ) {
      $rarity = 'common';
    }

    $color = strtolower( trim( (string) ( $raw['color'] ?? 'cyan' ) ) );
    if ( ! in_array( $color, self::BADGE_COLORS, true ) ) {
      $color = 'cyan';
    }

    return [
      'title'       => self::clean_text( (string) ( $raw['title'] ?? '' ), 120 ),
      'description' => self::clean_text( (string) ( $raw['description'] ?? '' ), 1000 ),
      'icon'        => self::clean_icon( (string) ( $raw['icon'] ?? '' ), 'fad fa-award' ),
      'color'       => $color,
      'rarity'      => $rarity,
      'unlock_hint' => self::clean_text( (string) ( $raw['unlock_hint'] ?? '' ), 160 ),
      'active'      => array_key_exists( 'active', $raw ) ? (bool) $raw['active'] : true,
    ];
  }

  /**
   * Sanitize an audited admin currency adjustment payload.
   *
   * @param array $raw
   * @return array
   */
  public static function sanitize_member_adjustment( array $raw ): array {
    $xp = self::clamp_int( $raw['xp_delta'] ?? 0, -1000000, 1000000 );
    $ap = self::clamp_int( $raw['ap_delta'] ?? 0, -100000, 100000 );
    $gp = self::clamp_int( $raw['gp_delta'] ?? 0, -10000000, 10000000 );

    return [
      'xp_delta'  => $xp,
      'ap_delta'  => $ap,
      'gp_delta'  => $gp,
      'reason'    => self::clean_text( (string) ( $raw['reason'] ?? 'Admin adjustment' ), 200 ) ?: 'Admin adjustment',
      'has_delta' => ( 0 !== $xp ) || ( 0 !== $ap ) || ( 0 !== $gp ),
    ];
  }

  /**
   * Sanitize a map of custom site currency/stat rewards (slug => integer).
   *
   * @param mixed $raw
   * @return array
   */
  public static function sanitize_custom_rewards( $raw ): array {
    if ( ! is_array( $raw ) ) {
      return [];
    }
    $clean = [];
    foreach ( $raw as $slug => $amount ) {
      $key = preg_replace( '/[^a-z0-9_]/', '', strtolower( trim( (string) $slug ) ) );
      $val = self::clamp_int( $amount, -1000000, 1000000 );
      if ( is_string( $key ) && '' !== $key && ! in_array( $key, [ 'xp', 'ap', 'gp' ], true ) && 0 !== $val ) {
        $clean[ substr( $key, 0, 32 ) ] = $val;
      }
    }
    return $clean;
  }

  private static function clean_text( string $text, int $max_len ): string {
    $stripped = trim( strip_tags( $text ) );
    return substr( $stripped, 0, $max_len );
  }

  private static function clean_icon( string $raw, string $fallback ): string {
    $clean = preg_replace( '/[^a-z0-9 -]/', '', strtolower( trim( $raw ) ) );
    if ( ! is_string( $clean ) || '' === $clean ) {
      return $fallback;
    }
    return substr( $clean, 0, 64 );
  }

  private static function clamp_int( $value, int $min, int $max ): int {
    return max( $min, min( $max, (int) round( (float) $value ) ) );
  }
}
