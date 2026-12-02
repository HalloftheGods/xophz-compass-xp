/**
 * End-to-end tests for Xophz_Compass_Xp_System_Actions, Xophz_Compass_Xp_Goal_Evaluator,
 * Xophz_Compass_Xp_Blueprints, Xophz_Compass_Xp_Actions, and Xophz_Compass_Xp_Goals
 * across 4 real gamification verticals (Retail, Family Chores, Workplace/Sales, Fitness).
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, assert, assertNoEmDashes } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { runPhpJson, lintPhpFile } from '../../xophz-compass/tests/harness/php-executor.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PLUGIN_ROOT = path.join(HERE, '..');
const FILES = [
  path.join(PLUGIN_ROOT, 'includes/automation/class-xophz-compass-xp-system-actions.php'),
  path.join(PLUGIN_ROOT, 'includes/automation/class-xophz-compass-xp-goal-evaluator.php'),
  path.join(PLUGIN_ROOT, 'includes/automation/class-xophz-compass-xp-blueprint-catalog.php'),
  path.join(PLUGIN_ROOT, 'includes/automation/class-xophz-compass-xp-blueprints.php'),
  path.join(PLUGIN_ROOT, 'admin/class-xophz-compass-xp-actions.php'),
  path.join(PLUGIN_ROOT, 'admin/class-xophz-compass-xp-goals.php'),
  path.join(PLUGIN_ROOT, 'includes/catalog/class-xophz-compass-xp-catalog-rest.php'),
  path.join(PLUGIN_ROOT, 'includes/triggers/class-xophz-compass-xp-triggers.php'),
  path.join(PLUGIN_ROOT, 'includes/triggers/class-xophz-compass-xp-referrals.php'),
  path.join(PLUGIN_ROOT, 'includes/class-xophz-compass-xp.php'),
];

const HARNESS = `
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['xp_v'] = [
  'now'       => strtotime( '2026-03-02T12:00:00Z' ),
  'next_post' => 200,
  'posts'     => [],
  'postmeta'  => [],
  'usermeta'  => [],
  'options'   => [],
  'hooks'     => [],
  'filters'   => [],
  'users'     => [
    7 => (object) [ 'ID' => 7, 'user_login' => 'alex', 'display_name' => 'Alex', 'user_email' => 'alex@example.test', 'roles' => [ 'customer' ] ],
    9 => (object) [ 'ID' => 9, 'user_login' => 'morgan', 'display_name' => 'Morgan', 'user_email' => 'morgan@example.test', 'roles' => [ 'customer' ] ],
  ],
];

function current_time( $type ) { return 'timestamp' === $type ? $GLOBALS['xp_v']['now'] : gmdate( 'Y-m-d H:i:s', $GLOBALS['xp_v']['now'] ); }
function get_option( $k, $default = false ) { return array_key_exists( $k, $GLOBALS['xp_v']['options'] ) ? $GLOBALS['xp_v']['options'][$k] : $default; }
function update_option( $k, $v ) { $GLOBALS['xp_v']['options'][$k] = $v; return true; }
function wp_parse_args( $a, $d = [] ) { return array_merge( $d, is_array( $a ) ? $a : [] ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_current_blog_id() { return 1; }
function is_multisite() { return false; }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_title( $s ) { return strtolower( trim( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', (string) $s ), '-' ) ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\\-]/', '', strtolower( (string) $s ) ); }
function get_current_user_id() { return 7; }
function get_user_by( $f, $v ) { return $GLOBALS['xp_v']['users'][(int) $v] ?? false; }
function get_users( $args = [] ) { return array_values( $GLOBALS['xp_v']['users'] ); }
function get_avatar_url( $uid ) { return 'https://example.test/avatar/' . (int) $uid; }
function rest_ensure_response( $d ) { return $d; }
function rest_url( $p = '' ) { return 'https://example.test/wp-json/' . ltrim( $p, '/' ); }
function __( $t, ...$a ) { return $t; }

function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
  $GLOBALS['xp_v']['filters'][$tag][$prio][] = $cb;
}
function apply_filters( $tag, $val, ...$args ) {
  $bucket = $GLOBALS['xp_v']['filters'][$tag] ?? [];
  ksort( $bucket );
  foreach ( $bucket as $cbs ) {
    foreach ( $cbs as $cb ) { $val = $cb( $val, ...$args ); }
  }
  return $val;
}
function add_action( $tag, $cb, $prio = 10, $args = 1 ) {
  $GLOBALS['xp_v']['hooks'][$tag][$prio][] = $cb;
}
function do_action( $tag, ...$args ) {
  $bucket = $GLOBALS['xp_v']['hooks'][$tag] ?? [];
  ksort( $bucket );
  foreach ( $bucket as $cbs ) {
    foreach ( $cbs as $cb ) { call_user_func_array( $cb, $args ); }
  }
}

function get_user_meta( $uid, $key = '', $single = false ) {
  $map = $GLOBALS['xp_v']['usermeta'][$uid] ?? [];
  if ( '' === $key ) {
    $out = [];
    foreach ( $map as $k => $v ) { $out[$k] = [ $v ]; }
    return $out;
  }
  if ( ! array_key_exists( $key, $map ) ) { return $single ? '' : []; }
  return $single ? $map[$key] : [ $map[$key] ];
}
function update_user_meta( $uid, $key, $val ) { $GLOBALS['xp_v']['usermeta'][$uid][$key] = $val; return true; }

function wp_insert_post( $data ) {
  $id = ++$GLOBALS['xp_v']['next_post'];
  $GLOBALS['xp_v']['posts'][$id] = (object) [
    'ID' => $id, 'post_type' => $data['post_type'], 'post_title' => $data['post_title'],
    'post_name' => $data['post_name'] ?? sanitize_title( $data['post_title'] ),
    'post_content' => $data['post_content'] ?? '', 'post_status' => $data['post_status'] ?? 'publish',
  ];
  return $id;
}
function wp_update_post( $data ) {
  $id = (int) ( $data['ID'] ?? 0 );
  if ( ! isset( $GLOBALS['xp_v']['posts'][$id] ) ) { return 0; }
  foreach ( [ 'post_title', 'post_content', 'post_status', 'post_name' ] as $f ) {
    if ( isset( $data[$f] ) ) { $GLOBALS['xp_v']['posts'][$id]->$f = $data[$f]; }
  }
  return $id;
}
function wp_delete_post( $id ) {
  unset( $GLOBALS['xp_v']['posts'][(int) $id], $GLOBALS['xp_v']['postmeta'][(int) $id] );
  return true;
}
function get_post( $id ) { return $GLOBALS['xp_v']['posts'][(int) $id] ?? null; }
function get_the_title( $id ) { return $GLOBALS['xp_v']['posts'][(int) $id]->post_title ?? ''; }
function get_posts( $args ) {
  $pt = $args['post_type'] ?? '';
  $st = $args['post_status'] ?? null;
  $out = [];
  foreach ( $GLOBALS['xp_v']['posts'] as $p ) {
    if ( $p->post_type !== $pt ) continue;
    if ( is_array( $st ) && ! in_array( $p->post_status, $st, true ) ) continue;
    if ( is_string( $st ) && 'any' !== $st && $p->post_status !== $st ) continue;
    $out[] = $p;
  }
  return $out;
}
function get_post_meta( $id, $key, $single = false ) {
  $val = $GLOBALS['xp_v']['postmeta'][(int) $id][$key] ?? '';
  return $single ? $val : [ $val ];
}
function update_post_meta( $id, $key, $val ) { $GLOBALS['xp_v']['postmeta'][(int) $id][$key] = $val; return true; }

class WP_Error {
  public $code; public $message; public $data;
  public function __construct( $c, $m, $d = [] ) { $this->code = $c; $this->message = $m; $this->data = $d; }
}
class WP_REST_Server { const READABLE = 'GET'; const CREATABLE = 'POST'; const DELETABLE = 'DELETE'; }
class WP_REST_Request {
  private $params;
  public function __construct( $p = [] ) { $this->params = $p; }
  public function get_param( $k ) { return $this->params[$k] ?? null; }
  public function get_json_params() { return $this->params; }
}
class WP_Query {
  public $posts = [];
  public function __construct( $args = [] ) { $this->posts = get_posts( $args ); }
}

class Fake_Vert_Wpdb {
  public $prefix = 'wp_';
  public $insert_id = 0;
  public $rows = [];
  public function prepare( $sql, ...$args ) { return [ 'sql' => $sql, 'args' => $args ]; }
  public function insert( $table, $data ) {
    foreach ( $this->rows as $r ) { if ( $r['idempotency_key'] === $data['idempotency_key'] ) { return false; } }
    $this->insert_id++;
    $data['id'] = $this->insert_id;
    $this->rows[] = $data;
    return 1;
  }
  public function get_row( $q, $output = ARRAY_A ) {
    $sql = $q['sql']; $args = $q['args'];
    if ( str_contains( $sql, 'WHERE idempotency_key =' ) ) {
      foreach ( $this->rows as $r ) { if ( $r['idempotency_key'] === $args[0] ) { return $r; } }
    }
    return null;
  }
  public function get_var( $q ) {
    $sql = $q['sql']; $args = $q['args'];
    if ( str_contains( $sql, 'COALESCE(SUM(ap_delta), 0)' ) ) {
      $uid = (int) $args[0]; $cutoff = (string) $args[2]; $sum = 0;
      foreach ( $this->rows as $r ) {
        if ( (int) $r['user_id'] === $uid && ( $r['created_at'] ?? '' ) >= $cutoff ) { $sum += (int) $r['ap_delta']; }
      }
      return $sum;
    }
    return 0;
  }
}

$wpdb = new Fake_Vert_Wpdb();

require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/commerce/class-xophz-compass-xp-commerce-math.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/ledger/class-xophz-compass-xp-ledger.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-settings.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-registry.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-players.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-logs.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/catalog/class-xophz-compass-xp-catalog-rules.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/catalog/class-xophz-compass-xp-catalog-rest.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/automation/class-xophz-compass-xp-system-actions.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/automation/class-xophz-compass-xp-goal-evaluator.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/automation/class-xophz-compass-xp-blueprint-catalog.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/automation/class-xophz-compass-xp-blueprints.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-actions.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-goals.php';

$xp_logs    = new Xophz_Compass_Xp_Logs( 'xophz-compass-xp', '1.0.0' );
$xp_players = new Xophz_Compass_Xp_Players( 'xophz-compass-xp', '1.0.0' );
$xp_actions = new Xophz_Compass_Xp_Actions( 'xophz-compass-xp', '1.0.0' );
$xp_goals   = new Xophz_Compass_Xp_Goals( 'xophz-compass-xp', '1.0.0' );

add_action( 'xophz_compass_record_action', [ $xp_logs, 'record_log' ], 10, 3 );
add_action( 'xophz_compass_record_action', [ $xp_players, 'handle_action_xp_reward' ], 20, 3 );
add_action( 'xophz_compass_record_action', [ $xp_goals, 'evaluate_goals' ], 20, 3 );
`;

describe('XP Automation: lint and hygiene', () => {
  it('lints all automation, backend, and updated PHP files with zero em dashes', () => {
    for (const f of FILES) {
      lintPhpFile(f);
      assertNoEmDashes(fs.readFileSync(f, 'utf8'), path.basename(f));
    }
  });
});

describe('Pre-Existing System Actions Catalog', () => {
  it('combines built-ins, saved wp actions, discovered xp_log slugs, hooks, and filtered stats', () => {
    const res = runPhpJson(`${HARNESS}
      add_filter( 'xophz_compass_register_stats', function( $s ) {
        $s['kudos_score'] = [ 'slug' => 'kudos_score', 'label' => 'Team Kudos', 'behavior' => 'cumulative', 'default' => 0 ];
        return $s;
      } );

      $saved = $xp_actions->rest_save_action( new WP_REST_Request( [
        'title' => 'Chore Completed',
        'action_slug' => 'chore_completed',
        'data_schema' => [ [ 'key' => 'minutes', 'type' => 'number', 'description' => 'Minutes' ] ],
      ] ) );

      do_action( 'xophz_compass_record_action', 'webhook_order_synced', 7, [ 'ref' => 'z1' ] );
      do_action( 'xophz_compass_record_action', 'Purchased: Coffee', 7, [] );

      $catalog = Xophz_Compass_Xp_System_Actions::get_catalog();
      echo json_encode( [ 'saved' => $saved, 'catalog' => $catalog ] );
    `);

    assert.equal(res.saved.action_slug, 'chore_completed');
    const sysSlugs = res.catalog.system_actions.map((a) => a.action_slug);
    assert(sysSlugs.includes('bazaar_pos_purchase'));
    assert(sysSlugs.includes('dal_hosted_flight'));
    assert(sysSlugs.includes('task_completed'));
    assert.equal(res.catalog.custom_actions.length, 1);
    assert.equal(res.catalog.custom_actions[0].action_slug, 'chore_completed');
    const discSlugs = res.catalog.discovered_actions.map((a) => a.action_slug);
    assert(discSlugs.includes('webhook_order_synced'));
    assert(!discSlugs.includes('Purchased: Coffee'));
    const statSlugs = res.catalog.stats.map((s) => s.slug);
    assert(statSlugs.includes('kudos_score'));
    assert(statSlugs.includes('active_ap'));
  });
});

describe('Vertical 1: Retail & Bazaar VIP Loyalty', () => {
  it('installs idempotently, sums monthly spend, and cascades into chained VIP Superfan milestone', () => {
    const res = runPhpJson(`${HARNESS}
      $b1 = Xophz_Compass_Xp_Blueprints::install_blueprint( 'retail_loyalty' );
      $b2 = Xophz_Compass_Xp_Blueprints::install_blueprint( 'retail_loyalty' );

      $r1 = $xp_goals->simulate_action( 'bazaar_pos_purchase', 7, [ 'total' => 120, 'order_id' => 1 ], true );
      $r2 = $xp_goals->simulate_action( 'bazaar_pos_purchase', 7, [ 'total' => 150, 'order_id' => 2 ], true );

      $xp_goals->simulate_action( 'product_review', 7, [ 'product_id' => 10 ], true );
      $xp_goals->simulate_action( 'product_review', 7, [ 'product_id' => 11 ], true );
      $r3 = $xp_goals->simulate_action( 'product_review', 7, [ 'product_id' => 12 ], true );

      $stats  = Xophz_Compass_Xp_Players::get_user_stats( 7 );
      $ap_30d = Xophz_Compass_Xp_Ledger::get_user_ap_in_window( 7, 30 * DAY_IN_SECONDS, 1, $GLOBALS['xp_v']['now'] );
      $badges = json_decode( get_user_meta( 7, '_xp_unlocked_badges', true ), true );

      echo json_encode( [
        'g1' => $b1['installed']['goals'],
        'g2' => $b2['installed']['goals'],
        'w1' => array_column( $r1['won_goals'], 'title' ),
        'w2' => array_column( $r2['won_goals'], 'title' ),
        'w3' => array_column( $r3['won_goals'], 'title' ),
        'xp' => $stats['total_xp'],
        'gp' => $stats['total_gp'],
        'ap_30d' => $ap_30d,
        'badge_count' => count( $badges ),
      ] );
    `);

    assert.equal(JSON.stringify(res.g1), JSON.stringify(res.g2));
    assert(res.w1.includes('First Purchase Bonus'));
    assert(res.w2.includes('Monthly Big Spender'));
    assert(res.w3.includes('VIP Reviewer'));
    assert(res.w3.includes('VIP Superfan Milestone'));
    assert.equal(res.xp, 750);
    assert.equal(res.gp, 1750);
    assert.equal(res.ap_30d, 25);
    assert.equal(res.badge_count, 3);
  });
});

describe('Vertical 2: Family & Home Chores (Period Buckets)', () => {
  it('resets weekly helper count cleanly across calendar weeks and sums monthly minutes', () => {
    const res = runPhpJson(`${HARNESS}
      Xophz_Compass_Xp_Blueprints::install_blueprint( 'family_chores' );

      // Week 1: 5 chores across 2 days (chore #4 crosses 100 monthly minutes, chore #5 wins weekly)
      $xp_goals->simulate_action( 'chore_completed', 7, [ 'minutes' => 25 ], true );
      $r_same_day = $xp_goals->simulate_action( 'chore_completed', 7, [ 'minutes' => 25 ], true );
      $GLOBALS['xp_v']['now'] += DAY_IN_SECONDS;
      $xp_goals->simulate_action( 'chore_completed', 7, [ 'minutes' => 25 ], true );
      $r_min100 = $xp_goals->simulate_action( 'chore_completed', 7, [ 'minutes' => 25 ], true );
      $r_wk1    = $xp_goals->simulate_action( 'chore_completed', 7, [ 'minutes' => 25 ], true );

      // Jump 7 days to Week 2: count = 1 MUST NOT re-win Weekly Helper Hero immediately
      $GLOBALS['xp_v']['now'] += 7 * DAY_IN_SECONDS;
      $r_wk2_1 = $xp_goals->simulate_action( 'chore_completed', 7, [ 'minutes' => 10 ], true );
      for ( $i = 0; $i < 4; $i++ ) {
        $r_wk2_5 = $xp_goals->simulate_action( 'chore_completed', 7, [ 'minutes' => 10 ], true );
      }

      echo json_encode( [
        'same_day_won' => array_column( $r_same_day['won_goals'], 'title' ),
        'min100_won'   => array_column( $r_min100['won_goals'], 'title' ),
        'wk1_won'      => array_column( $r_wk1['won_goals'], 'title' ),
        'wk2_1_won'    => array_column( $r_wk2_1['won_goals'], 'title' ),
        'wk2_5_won'    => array_column( $r_wk2_5['won_goals'], 'title' ),
        'badges'       => json_decode( get_user_meta( 7, '_xp_unlocked_badges', true ), true ),
      ] );
    `);

    assert.equal(res.same_day_won.length, 0);
    assert(res.min100_won.includes('100 Minutes of Helping'));
    assert(res.wk1_won.includes('Weekly Helper Hero'));
    assert(!res.wk2_1_won.includes('Weekly Helper Hero'));
    assert(res.wk2_1_won.includes('Daily Chore Check-In'));
    assert(res.wk2_5_won.includes('Weekly Helper Hero'));
    assert.equal(res.badges.length, 1);
  });
});

describe('Vertical 3: Workplace & Sales Incentives', () => {
  it('attaches _goal_config wp_hook dynamically, gates on xp_level, and awards custom stats', () => {
    const res = runPhpJson(`${HARNESS}
      Xophz_Compass_Xp_Blueprints::install_blueprint( 'workplace_sales' );
      $xp_goals->register_dynamic_hooks();

      do_action( 'user_register', 9 );
      $after_reg = Xophz_Compass_Xp_Players::get_user_stats( 9 );

      // Closing $12k at Lv 1 should NOT win Monthly Closer (requires Lv 2)
      $r_lv1 = $xp_goals->simulate_action( 'deal_closed', 9, [ 'deal_value' => 12000, 'tier' => 'enterprise' ], true );

      // Raise XP past Lv 2 threshold (1697 XP) via task_completed bridge + First Ship;
      // crossing into Lv 2 triggers level_up which automatically unlocks Monthly Closer.
      $r_ship = $xp_goals->simulate_action( 'pr_merged', 9, [ 'repo' => 'compass' ], true );
      $badges_before_lv2 = json_decode( get_user_meta( 9, '_xp_unlocked_badges', true ), true ) ?: [];
      $t_onboard = Xophz_Compass_Xp_Catalog_Rest::save_task([ 'title' => 'Sales Training', 'xp' => 1600, 'gp' => 0, 'ap' => 0 ]);
      Xophz_Compass_Xp_Catalog_Rest::complete_task( $t_onboard['item']['id'], 9 );
      $badges_after_lv2 = json_decode( get_user_meta( 9, '_xp_unlocked_badges', true ), true ) ?: [];

      for ( $i = 0; $i < 5; $i++ ) {
        $xp_goals->simulate_action( 'kudos_received', 9, [ 'from' => 'alex' ], true );
      }
      $final = Xophz_Compass_Xp_Players::get_user_stats( 9 );

      echo json_encode( [
        'xp_after_reg' => $after_reg['total_xp'],
        'lv1_won'      => array_column( $r_lv1['won_goals'], 'title' ),
        'ship_won'     => array_column( $r_ship['won_goals'], 'title' ),
        'b_before_lv2' => count( $badges_before_lv2 ),
        'b_after_lv2'  => count( $badges_after_lv2 ),
        'kudos_stat'   => (int) ( ( (array) $final['stats'] )['kudos_score'] ?? 0 ),
        'final_gp'     => $final['total_gp'],
      ] );
    `);

    assert.equal(res.xp_after_reg, 100);
    assert(!res.lv1_won.includes('Monthly Closer'));
    assert(res.ship_won.includes('First Ship'));
    assert.equal(res.b_before_lv2, 1);
    assert.equal(res.b_after_lv2, 2);
    assert.equal(res.kudos_stat, 5);
    assert.equal(res.final_gp, 1000);
  });
});

describe('Vertical 4: Fitness & Community + Simulator & Delete', () => {
  it('supports dry-run simulation without mutating DB, single/sum thresholds, pre-existing DAL actions, and deletion', () => {
    const res = runPhpJson(`${HARNESS}
      $installed = Xophz_Compass_Xp_Blueprints::install_blueprint( 'fitness_community' );

      $dry = $xp_goals->simulate_action( 'log_steps', 7, [ 'steps' => 11000 ], false );
      $after_dry = Xophz_Compass_Xp_Players::get_user_stats( 7 );

      $under = $xp_goals->simulate_action( 'log_steps', 7, [ 'steps' => 6000 ], true );
      $over  = $xp_goals->simulate_action( 'log_steps', 7, [ 'steps' => 11000 ], true );

      $xp_goals->simulate_action( 'dal_hosted_flight', 7, [], true );
      $xp_goals->simulate_action( 'dal_hosted_flight', 7, [], true );
      $host = $xp_goals->simulate_action( 'dal_hosted_flight', 7, [], true );

      $del_goal   = $xp_goals->rest_delete_goal( new WP_REST_Request( [ 'id' => $installed['installed']['goals'][0] ] ) );
      $del_action = $xp_actions->rest_delete_action( new WP_REST_Request( [ 'id' => $installed['installed']['actions'][0] ] ) );

      echo json_encode( [
        'dry_won'        => array_column( $dry['won_goals'], 'title' ),
        'xp_after_dry'   => $after_dry['total_xp'],
        'under_won'      => array_column( $under['won_goals'], 'title' ),
        'over_won'       => array_column( $over['won_goals'], 'title' ),
        'host_won'       => array_column( $host['won_goals'], 'title' ),
        'del_goal_ok'    => $del_goal['success'] ?? false,
        'del_action_ok'  => $del_action['success'] ?? false,
      ] );
    `);

    assert(res.dry_won.includes('10k Step Day'));
    assert.equal(res.xp_after_dry, 0);
    assert(!res.under_won.includes('10k Step Day'));
    assert(res.over_won.includes('10k Step Day'));
    assert(res.host_won.includes('Community Host'));
    assert.equal(res.del_goal_ok, true);
    assert.equal(res.del_action_ok, true);
  });
});
