<?php

/**
 * Pure and usermeta-backed evaluation engine for XP Goals.
 *
 * Handles period-bucketed action counters (lifetime, daily, weekly, monthly),
 * payload field matching, custom stat / rolling AP / XP level requirements,
 * ANY/ALL rule composition, calendar frequency gates, and WP hook extraction.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/automation
 */

class Xophz_Compass_Xp_Goal_Evaluator {

  const TIMEFRAMES = [ 'lifetime', 'daily', 'weekly', 'monthly' ];

  /**
   * Return usermeta suffix map for lifetime and calendar-reset buckets.
   *
   * @return array<string, string>
   */
  public static function get_bucket_keys( string $metric_key, int $timestamp ): array {
    unset( $metric_key );
    return [
      'lifetime' => '',
      'daily'    => '_d_' . gmdate( 'Ymd', $timestamp ),
      'weekly'   => '_w_' . gmdate( 'oW', $timestamp ),
      'monthly'  => '_m_' . gmdate( 'Ym', $timestamp ),
    ];
  }

  /**
   * Increment action occurrence counters and numeric/categorical payload metrics
   * across lifetime, daily, weekly, and monthly buckets.
   */
  public static function record_action_metrics( int $user_id, string $action_name, array $payload, int $timestamp ): array {
    $metric_key = sanitize_text_field( $action_name );
    if ( '' === $metric_key || '__goal_chain__' === $metric_key ) {
      return [];
    }

    $buckets = self::get_bucket_keys( $metric_key, $timestamp );
    $counts  = [];

    foreach ( $buckets as $tf => $suffix ) {
      $count_key    = "_xp_metric_{$metric_key}{$suffix}";
      $new_count    = (float) get_user_meta( $user_id, $count_key, true ) + 1.0;
      $counts[ $tf ] = $new_count;
      update_user_meta( $user_id, $count_key, $new_count );

      foreach ( $payload as $key => $value ) {
        $safe_key = sanitize_key( (string) $key );
        if ( '' === $safe_key ) {
          continue;
        }
        if ( is_numeric( $value ) ) {
          $sum_key = "_xp_metric_{$metric_key}{$suffix}_sum_{$safe_key}";
          $new_sum = (float) get_user_meta( $user_id, $sum_key, true ) + (float) $value;
          update_user_meta( $user_id, $sum_key, $new_sum );
        }
        if ( is_scalar( $value ) ) {
          $safe_val = sanitize_key( strtolower( (string) $value ) );
          if ( '' !== $safe_val ) {
            $kv_key = "_xp_metric_{$metric_key}_kv_{$safe_key}_{$safe_val}{$suffix}";
            $kv_val = (float) get_user_meta( $user_id, $kv_key, true ) + 1.0;
            update_user_meta( $user_id, $kv_key, $kv_val );
          }
        }
      }
    }

    return $counts;
  }

  public static function compare( float $actual, string $op, float $target ): bool {
    switch ( $op ) {
      case '=':
      case '==':
        return abs( $actual - $target ) < 0.00001;
      case '<=':
        return $actual <= $target;
      case '>':
        return $actual > $target;
      case '<':
        return $actual < $target;
      case '!=':
        return abs( $actual - $target ) >= 0.00001;
      case '>=':
      default:
        return $actual >= $target;
    }
  }

  public static function payload_matches( array $payload, array $req ): bool {
    $field_key    = sanitize_key( (string) ( $req['field_key'] ?? '' ) );
    $field_equals = trim( (string) ( $req['field_equals'] ?? '' ) );
    if ( '' === $field_key || '' === $field_equals ) {
      return true;
    }
    $actual = null;
    if ( array_key_exists( $field_key, $payload ) ) {
      $actual = $payload[ $field_key ];
    } elseif ( isset( $req['field_key'] ) && array_key_exists( (string) $req['field_key'], $payload ) ) {
      $actual = $payload[ (string) $req['field_key'] ];
    }
    if ( null === $actual || ! is_scalar( $actual ) ) {
      return false;
    }
    return strtolower( trim( (string) $actual ) ) === strtolower( $field_equals );
  }

  /**
   * Read XP/AP/GP, rolling active AP, or any custom stat balance for a user.
   */
  public static function read_user_stat_value( int $user_id, string $stat_slug, int $timestamp ): float {
    if ( 'active_ap' === $stat_slug && class_exists( 'Xophz_Compass_Xp_Ledger' ) ) {
      $commerce    = class_exists( 'Xophz_Compass_Xp_Settings' ) ? Xophz_Compass_Xp_Settings::get_commerce_settings() : [];
      $window_days = max( 1, (int) ( $commerce['ap_window_days'] ?? 30 ) );
      $day_sec     = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
      return Xophz_Compass_Xp_Ledger::get_user_ap_in_window( $user_id, $window_days * $day_sec, null, $timestamp );
    }

    if ( class_exists( 'Xophz_Compass_Xp_Players' ) ) {
      $stats = Xophz_Compass_Xp_Players::get_user_stats( $user_id );
      if ( in_array( $stat_slug, [ 'xp', 'ap', 'gp' ], true ) ) {
        return (float) ( $stats[ "total_{$stat_slug}" ] ?? 0 );
      }
      if ( 'level' === $stat_slug || 'xp_level' === $stat_slug ) {
        return (float) ( $stats['level'] ?? 1 );
      }
      $custom = isset( $stats['stats'] ) ? (array) $stats['stats'] : [];
      return (float) ( $custom[ $stat_slug ] ?? 0 );
    }

    if ( in_array( $stat_slug, [ 'xp', 'ap', 'gp' ], true ) ) {
      return (float) get_user_meta( $user_id, "_xp_total_{$stat_slug}", true );
    }
    return (float) get_user_meta( $user_id, "_xp_stat_{$stat_slug}", true );
  }

  /**
   * Evaluate one goal requirement with full pass/fail trace for live or dry-run runs.
   */
  public static function evaluate_requirement(
    array $req,
    int $user_id,
    string $last_action_slug,
    array $payload,
    int $timestamp,
    bool $is_dry_run = false
  ): array {
    $rule = (string) ( $req['rule'] ?? '' );

    if ( 'specific_event' === $rule ) {
      $slug   = (string) ( $req['action_slug'] ?? '' );
      $passed = '' !== $slug && $last_action_slug === $slug && self::payload_matches( $payload, $req );
      return [
        'passed'   => $passed,
        'rule'     => $rule,
        'actual'   => $last_action_slug,
        'expected' => $slug,
        'detail'   => $passed ? "Matched event {$slug}" : "Waiting for {$slug}",
      ];
    }

    if ( 'metric_threshold' === $rule ) {
      return self::evaluate_metric_threshold( $req, $user_id, $last_action_slug, $payload, $timestamp, $is_dry_run );
    }

    if ( 'has_points' === $rule ) {
      $stat   = (string) ( $req['point_type'] ?? 'xp' );
      $target = (float) ( $req['target'] ?? 0 );
      $op     = (string) ( $req['operator'] ?? '>=' );
      $actual = self::read_user_stat_value( $user_id, $stat, $timestamp );
      $passed = self::compare( $actual, $op, $target );
      return [
        'passed'   => $passed,
        'rule'     => $rule,
        'actual'   => $actual,
        'expected' => "{$op} {$target} {$stat}",
        'detail'   => "{$stat} is {$actual} (needs {$op} {$target})",
      ];
    }

    if ( 'xp_level' === $rule ) {
      $target = max( 1.0, (float) ( $req['target'] ?? 1 ) );
      $op     = (string) ( $req['operator'] ?? '>=' );
      $level  = self::read_user_stat_value( $user_id, 'level', $timestamp );
      $passed = self::compare( $level, $op, $target );
      return [
        'passed'   => $passed,
        'rule'     => $rule,
        'actual'   => $level,
        'expected' => "Lv {$op} {$target}",
        'detail'   => "Level {$level} (needs {$op} {$target})",
      ];
    }

    if ( 'goals_completed' === $rule ) {
      $targets      = is_array( $req['target_goals'] ?? null ) ? $req['target_goals'] : [];
      $needed       = (int) ( $req['target_count'] ?? max( 1, count( $targets ) ) );
      $won_raw      = get_user_meta( $user_id, '_xp_won_goals', true );
      $won_ids      = is_string( $won_raw ) && '' !== $won_raw ? json_decode( $won_raw, true ) : [];
      $won_int      = is_array( $won_ids ) ? array_map( 'intval', $won_ids ) : [];
      $matched      = 0;
      foreach ( $targets as $tid ) {
        if ( in_array( (int) $tid, $won_int, true ) ) {
          $matched++;
        }
      }
      $passed = ! empty( $targets ) && $matched >= $needed;
      return [
        'passed'   => $passed,
        'rule'     => $rule,
        'actual'   => $matched,
        'expected' => $needed,
        'detail'   => "Completed {$matched}/{$needed} milestone goals",
      ];
    }

    if ( 'wp_hook' === $rule ) {
      $hook   = (string) ( $req['hook_name'] ?? '' );
      $passed = '' !== $hook && $last_action_slug === 'wp_hook:' . $hook && self::payload_matches( $payload, $req );
      return [
        'passed'   => $passed,
        'rule'     => $rule,
        'actual'   => $last_action_slug,
        'expected' => "wp_hook:{$hook}",
        'detail'   => $passed ? "Hook {$hook} fired" : "Waiting for hook {$hook}",
      ];
    }

    return [ 'passed' => false, 'rule' => $rule, 'actual' => null, 'expected' => null, 'detail' => 'Unsupported rule' ];
  }

  private static function evaluate_metric_threshold(
    array $req,
    int $user_id,
    string $last_action_slug,
    array $payload,
    int $timestamp,
    bool $is_dry_run
  ): array {
    $slug        = sanitize_text_field( (string) ( $req['action_slug'] ?? '' ) );
    $target      = (float) ( $req['target'] ?? 0 );
    $op          = (string) ( $req['operator'] ?? '>=' );
    $metric_type = (string) ( $req['metric_type'] ?? 'count' );
    $schema_key  = sanitize_key( (string) ( $req['schema_key'] ?? '' ) );
    $timeframe   = in_array( (string) ( $req['timeframe'] ?? 'lifetime' ), self::TIMEFRAMES, true )
      ? (string) $req['timeframe']
      : 'lifetime';
    $suffix      = self::get_bucket_keys( $slug, $timestamp )[ $timeframe ];

    $same_action  = '' !== $slug && $last_action_slug === $slug;
    $field_match  = self::payload_matches( $payload, $req );
    $field_key    = sanitize_key( (string) ( $req['field_key'] ?? '' ) );
    $field_equals = sanitize_key( strtolower( trim( (string) ( $req['field_equals'] ?? '' ) ) ) );

    $actual = 0.0;
    if ( 'single' === $metric_type ) {
      if ( ! $same_action || ! $field_match || '' === $schema_key || ! isset( $payload[ $schema_key ] ) || ! is_numeric( $payload[ $schema_key ] ) ) {
        return [
          'passed'   => false,
          'rule'     => 'metric_threshold',
          'actual'   => 0,
          'expected' => "{$op} {$target} ({$schema_key})",
          'detail'   => "Waiting for {$slug}.{$schema_key} {$op} {$target}",
        ];
      }
      $actual = (float) $payload[ $schema_key ];
    } elseif ( 'sum' === $metric_type && '' !== $schema_key ) {
      $actual = (float) get_user_meta( $user_id, "_xp_metric_{$slug}{$suffix}_sum_{$schema_key}", true );
      if ( $is_dry_run && $same_action && $field_match && isset( $payload[ $schema_key ] ) && is_numeric( $payload[ $schema_key ] ) ) {
        $actual += (float) $payload[ $schema_key ];
      }
    } elseif ( '' !== $field_key && '' !== $field_equals ) {
      $actual = (float) get_user_meta( $user_id, "_xp_metric_{$slug}_kv_{$field_key}_{$field_equals}{$suffix}", true );
      if ( $is_dry_run && $same_action && $field_match ) {
        $actual += 1.0;
      }
    } else {
      $actual = (float) get_user_meta( $user_id, "_xp_metric_{$slug}{$suffix}", true );
      if ( $is_dry_run && $same_action ) {
        $actual += 1.0;
      }
    }

    $passed = self::compare( $actual, $op, $target );
    return [
      'passed'   => $passed,
      'rule'     => 'metric_threshold',
      'actual'   => $actual,
      'expected' => "{$op} {$target} ({$timeframe})",
      'detail'   => "{$slug} {$metric_type} [{$timeframe}] = {$actual} (needs {$op} {$target})",
    ];
  }

  /**
   * Evaluate all requirements using match_mode ('all' or 'any').
   */
  public static function evaluate_all(
    array $config,
    int $user_id,
    string $last_action_slug,
    array $payload,
    int $timestamp,
    bool $is_dry_run = false
  ): array {
    $reqs       = is_array( $config['requirements'] ?? null ) ? $config['requirements'] : [];
    $match_mode = 'any' === ( $config['match_mode'] ?? 'all' ) ? 'any' : 'all';
    if ( empty( $reqs ) ) {
      return [ 'passed' => false, 'match_mode' => $match_mode, 'checks' => [] ];
    }

    $checks      = [];
    $passed_cnt  = 0;
    foreach ( $reqs as $req ) {
      $check    = self::evaluate_requirement( is_array( $req ) ? $req : [], $user_id, $last_action_slug, $payload, $timestamp, $is_dry_run );
      $checks[] = $check;
      if ( ! empty( $check['passed'] ) ) {
        $passed_cnt++;
      }
    }

    $passed = 'any' === $match_mode
      ? $passed_cnt > 0
      : $passed_cnt === count( $reqs );

    return [ 'passed' => $passed, 'match_mode' => $match_mode, 'checks' => $checks ];
  }

  /**
   * Calendar-aligned goal frequency eligibility check.
   */
  public static function is_frequency_eligible(
    int $goal_id,
    string $frequency,
    int $user_id,
    array $unlocked_goals,
    int $timestamp
  ): bool {
    if ( 'one_time' === $frequency ) {
      return ! in_array( $goal_id, $unlocked_goals, true );
    }
    if ( 'unlimited' === $frequency ) {
      return true;
    }

    $last_won = (int) get_user_meta( $user_id, '_xp_goal_last_won_' . $goal_id, true );
    if ( $last_won <= 0 ) {
      return true;
    }

    if ( 'daily' === $frequency ) {
      return gmdate( 'Ymd', $last_won ) !== gmdate( 'Ymd', $timestamp );
    }
    if ( 'weekly' === $frequency ) {
      return gmdate( 'oW', $last_won ) !== gmdate( 'oW', $timestamp );
    }
    if ( 'monthly' === $frequency ) {
      return gmdate( 'Ym', $last_won ) !== gmdate( 'Ym', $timestamp );
    }
    return true;
  }

  /**
   * Resolve user ID and normalized payload from native WP/WC/COMPASS hook arguments.
   *
   * @return array{user_id: int, payload: array<string, mixed>}
   */
  public static function extract_hook_user_id( string $hook_name, array $args ): array {
    $user_id = 0;
    $payload = [];

    if ( 'user_register' === $hook_name && isset( $args[0] ) ) {
      $user_id = (int) $args[0];
      $payload = [ 'user_id' => $user_id ];
    } elseif ( 'wp_login' === $hook_name ) {
      $login   = is_string( $args[0] ?? null ) ? $args[0] : '';
      $user    = $args[1] ?? null;
      $user_id = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : 0;
      $payload = [ 'user_login' => $login ];
    } elseif ( in_array( $hook_name, [ 'woocommerce_payment_complete', 'woocommerce_order_status_completed' ], true ) && isset( $args[0] ) ) {
      $order = function_exists( 'wc_get_order' ) ? wc_get_order( $args[0] ) : ( is_object( $args[0] ) ? $args[0] : null );
      if ( is_object( $order ) && method_exists( $order, 'get_user_id' ) ) {
        $user_id = (int) $order->get_user_id();
        $payload = [
          'order_id' => method_exists( $order, 'get_id' ) ? (int) $order->get_id() : 0,
          'total'    => method_exists( $order, 'get_total' ) ? (float) $order->get_total() : 0.0,
        ];
      }
    } elseif ( 'xophz_compass_bazaar_pos_checkout_completed' === $hook_name && isset( $args[0] ) && is_object( $args[0] ) ) {
      $order = $args[0];
      if ( method_exists( $order, 'get_user_id' ) ) {
        $user_id = (int) $order->get_user_id();
        $payload = [
          'order_id' => method_exists( $order, 'get_id' ) ? (int) $order->get_id() : 0,
          'total'    => method_exists( $order, 'get_total' ) ? (float) $order->get_total() : 0.0,
        ];
      }
    } elseif ( 'publish_post' === $hook_name && isset( $args[1] ) && is_object( $args[1] ) && isset( $args[1]->post_author ) ) {
      $user_id = (int) $args[1]->post_author;
      $payload = [ 'post_id' => (int) ( $args[0] ?? 0 ) ];
    } elseif ( in_array( $hook_name, [ 'xophz_compass_newsletter_subscribed', 'xophz_compass_sms_subscribed' ], true ) && isset( $args[0] ) ) {
      $user_id = (int) $args[0];
    }

    if ( $user_id <= 0 && function_exists( 'get_current_user_id' ) ) {
      $user_id = (int) get_current_user_id();
    }

    return [ 'user_id' => $user_id, 'payload' => $payload ];
  }

  /**
   * Apply goal outcomes (XP/AP/GP via ledger, custom stats, and badge unlocks).
   */
  public static function apply_outcomes( array $outcomes_array, int $user_id, int $goal_id = 0, string $goal_title = '', ?int $now_ts = null ): void {
    foreach ( $outcomes_array as $outcome ) {
      $type = (string) ( $outcome['type'] ?? '' );

      if ( 'points' === $type ) {
        $amount     = (int) ( $outcome['amount'] ?? 0 );
        $point_type = sanitize_key( (string) ( $outcome['point_type'] ?? 'xp' ) );
        if ( $amount <= 0 || '' === $point_type ) continue;

        if ( in_array( $point_type, [ 'xp', 'ap', 'gp' ], true ) ) {
          if ( class_exists( 'Xophz_Compass_Xp_Ledger' ) ) {
            Xophz_Compass_Xp_Ledger::record( [
              'user_id'         => $user_id,
              'source_type'     => 'goal',
              'source_id'       => "xp_goal:{$goal_id}",
              'idempotency_key' => "goal_win:{$goal_id}:{$user_id}:" . uniqid( '', true ),
              'xp_delta'        => 'xp' === $point_type ? $amount : 0,
              'ap_delta'        => 'ap' === $point_type ? $amount : 0,
              'gp_delta'        => 'gp' === $point_type ? $amount : 0,
              'meta'            => [ 'goal_id' => $goal_id, 'title' => $goal_title ],
              'created_at'      => null !== $now_ts ? gmdate( 'Y-m-d H:i:s', $now_ts ) : null,
            ] );
          } elseif ( class_exists( 'Xophz_Compass_Xp_Players' ) ) {
            Xophz_Compass_Xp_Players::add_currency( $user_id, 'xp' === $point_type ? $amount : 0, 'ap' === $point_type ? $amount : 0, 'gp' === $point_type ? $amount : 0 );
          } else {
            update_user_meta( $user_id, "_xp_total_{$point_type}", (int) get_user_meta( $user_id, "_xp_total_{$point_type}", true ) + $amount );
          }
        } else {
          if ( class_exists( 'Xophz_Compass_Xp_Players' ) ) {
            Xophz_Compass_Xp_Players::modify_stat( $user_id, $point_type, $amount );
          } else {
            update_user_meta( $user_id, "_xp_stat_{$point_type}", (int) get_user_meta( $user_id, "_xp_stat_{$point_type}", true ) + $amount );
          }
        }
      } elseif ( 'badge_unlock' === $type ) {
        $badge_id = (int) ( $outcome['badge_id'] ?? 0 );
        if ( $badge_id <= 0 ) continue;
        $raw      = get_user_meta( $user_id, '_xp_unlocked_badges', true );
        $unlocked = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : [];
        $ids      = is_array( $unlocked ) ? array_map( 'intval', $unlocked ) : [];
        if ( ! in_array( $badge_id, $ids, true ) ) {
          $ids[] = $badge_id;
          update_user_meta( $user_id, '_xp_unlocked_badges', wp_json_encode( $ids ) );
          do_action( 'xophz_compass_badge_unlocked', $user_id, $badge_id, get_the_title( $badge_id ) );
        }
      }
    }
  }
}
