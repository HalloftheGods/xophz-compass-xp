/**
 * Tests for Xophz_Compass_Xp_Catalog_Rules and Xophz_Compass_Xp_Catalog_Rest:
 * Tasks (xp_achievement) with custom currency stats, Reward Shop (xp_accessory)
 * with GP redemption & stock decrement, Perks/Abilities (xp_ability), Badges
 * (xp_badge) with grant, and audited member adjustments.
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, assert, assertNoEmDashes } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { runPhpJson, lintPhpFile } from '../../xophz-compass/tests/harness/php-executor.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PLUGIN_ROOT = path.join(HERE, '..');
const FILES = [
  path.join(PLUGIN_ROOT, 'includes/catalog/class-xophz-compass-xp-catalog-rules.php'),
  path.join(PLUGIN_ROOT, 'includes/catalog/class-xophz-compass-xp-catalog-rest.php'),
];

const HARNESS = `
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['xp_c'] = [
  'next_post' => 100,
  'posts'     => [],
  'postmeta'  => [],
  'usermeta'  => [],
  'options'   => [],
  'users'     => [
    7 => (object) [ 'ID' => 7, 'user_login' => 'alex', 'display_name' => 'Alex', 'user_email' => 'alex@example.test', 'roles' => [ 'customer' ] ],
  ],
];

function get_option( $k, $default = false ) { return array_key_exists( $k, $GLOBALS['xp_c']['options'] ) ? $GLOBALS['xp_c']['options'][$k] : $default; }
function update_option( $k, $v ) { $GLOBALS['xp_c']['options'][$k] = $v; return true; }
function wp_parse_args( $a, $d = [] ) { return array_merge( $d, is_array( $a ) ? $a : [] ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_current_blog_id() { return 1; }
function is_multisite() { return false; }
function apply_filters( $t, $v, ...$a ) { return $v; }
function do_action( $t, ...$a ) {}
function get_user_by( $f, $v ) { return $GLOBALS['xp_c']['users'][(int) $v] ?? false; }
function get_users( $args = [] ) { return array_values( $GLOBALS['xp_c']['users'] ); }
function get_avatar_url( $uid ) { return 'https://example.test/avatar/' . (int) $uid; }
function get_user_meta( $uid, $key = '', $single = false ) {
  $map = $GLOBALS['xp_c']['usermeta'][$uid] ?? [];
  if ( '' === $key ) {
    $out = [];
    foreach ( $map as $k => $v ) { $out[$k] = [ $v ]; }
    return $out;
  }
  if ( ! array_key_exists( $key, $map ) ) { return $single ? '' : []; }
  return $single ? $map[$key] : [ $map[$key] ];
}
function update_user_meta( $uid, $key, $val ) { $GLOBALS['xp_c']['usermeta'][$uid][$key] = $val; return true; }
function wp_insert_post( $data ) {
  $id = ++$GLOBALS['xp_c']['next_post'];
  $GLOBALS['xp_c']['posts'][$id] = (object) [
    'ID' => $id, 'post_type' => $data['post_type'], 'post_title' => $data['post_title'],
    'post_content' => $data['post_content'] ?? '', 'post_status' => $data['post_status'] ?? 'publish',
  ];
  return $id;
}
function wp_update_post( $data ) {
  $id = (int) ( $data['ID'] ?? 0 );
  if ( ! isset( $GLOBALS['xp_c']['posts'][$id] ) ) { return 0; }
  foreach ( [ 'post_title', 'post_content', 'post_status' ] as $f ) {
    if ( isset( $data[$f] ) ) { $GLOBALS['xp_c']['posts'][$id]->$f = $data[$f]; }
  }
  return $id;
}
function wp_delete_post( $id ) { unset( $GLOBALS['xp_c']['posts'][(int) $id] ); return true; }
function get_post( $id ) { return $GLOBALS['xp_c']['posts'][(int) $id] ?? null; }
function get_posts( $args ) {
  $pt = $args['post_type'] ?? '';
  return array_values( array_filter( $GLOBALS['xp_c']['posts'], fn( $p ) => $p->post_type === $pt ) );
}
function get_post_meta( $id, $key, $single = false ) {
  $val = $GLOBALS['xp_c']['postmeta'][(int) $id][$key] ?? '';
  return $single ? $val : [ $val ];
}
function update_post_meta( $id, $key, $val ) { $GLOBALS['xp_c']['postmeta'][(int) $id][$key] = $val; return true; }

class Fake_Cat_Wpdb {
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
      $uid = (int) $args[0]; $sum = 0;
      foreach ( $this->rows as $r ) { if ( (int) $r['user_id'] === $uid ) { $sum += (int) $r['ap_delta']; } }
      return $sum;
    }
    return 0;
  }
}

$wpdb = new Fake_Cat_Wpdb();

require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/commerce/class-xophz-compass-xp-commerce-math.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/ledger/class-xophz-compass-xp-ledger.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-settings.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-players.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/commerce/class-xophz-compass-xp-commerce-bridge.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/catalog/class-xophz-compass-xp-catalog-rules.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/catalog/class-xophz-compass-xp-catalog-rest.php';
`;

describe('XP Catalog REST: lint and hygiene', () => {
  it('lints cleanly with zero em dashes', () => {
    for (const f of FILES) {
      lintPhpFile(f);
      assertNoEmDashes(fs.readFileSync(f, 'utf8'), path.basename(f));
    }
  });
});

describe('XP Catalog REST: CRUD, task completion, shop redemption, perks, badges, and adjustments', () => {
  it('creates tasks with custom stats, completes them, redeems GP shop items with stock cap, grants badges, and adjusts members', () => {
    const res = runPhpJson(`${HARNESS}
      $task = Xophz_Compass_Xp_Catalog_Rest::save_task([
        'title' => 'Close Sprint Ticket',
        'description' => 'Ship a verified PR',
        'xp' => 150, 'gp' => 500, 'ap' => 15,
        'custom_rewards' => [ 'kudos' => 3, 'xp' => 999 ],
        'repeat_every' => 'daily', 'category' => 'Engineering',
      ]);
      $done = Xophz_Compass_Xp_Catalog_Rest::complete_task( $task['item']['id'], 7 );

      $reward = Xophz_Compass_Xp_Catalog_Rest::save_reward([
        'title' => 'Half-Day PTO', 'gp_cost' => 400, 'stock' => 1, 'category' => 'Perks',
      ]);
      $redeem1 = Xophz_Compass_Xp_Catalog_Rest::redeem_reward( $reward['item']['id'], 7 );
      $redeem2 = Xophz_Compass_Xp_Catalog_Rest::redeem_reward( $reward['item']['id'], 7 );

      $perk = Xophz_Compass_Xp_Catalog_Rest::save_perk([
        'title' => 'Friday WFH', 'ap_cost' => 100, 'window_days' => 30, 'min_level' => 3, 'hook_key' => 'friday_wfh',
      ]);

      $badge = Xophz_Compass_Xp_Catalog_Rest::save_badge([
        'title' => 'Founding Member', 'color' => 'amber', 'rarity' => 'legendary', 'unlock_hint' => 'Early supporter',
      ]);
      $granted = Xophz_Compass_Xp_Catalog_Rest::grant_badge( $badge['item']['id'], 7 );

      $adj = Xophz_Compass_Xp_Catalog_Rest::adjust_member( 7, [ 'gp_delta' => 250, 'reason' => 'Welcome bonus' ], 1 );
      $stats = Xophz_Compass_Xp_Players::get_user_stats( 7 );

      echo json_encode([
        'task_custom' => $task['item']['custom_rewards'],
        'done_ok'     => $done['success'],
        'redeem1_ok'  => $redeem1['success'],
        'redeem1_stk' => $redeem1['reward']['stock'],
        'redeem2_rsn' => $redeem2['reason'],
        'perk_key'    => $perk['item']['hook_key'],
        'badge_rar'   => $badge['item']['rarity'],
        'granted_cnt' => $granted['unlocked_count'],
        'adj_ok'      => $adj['success'],
        'final_gp'    => $stats['total_gp'],
        'final_xp'    => $stats['total_xp'],
        'kudos_stat'  => (int) get_user_meta( 7, '_xp_stat_kudos', true ),
      ]);`);

    assert.deepStrictEqual(res.task_custom, { kudos: 3 });
    assert.strictEqual(res.done_ok, true);
    assert.strictEqual(res.redeem1_ok, true);
    assert.strictEqual(res.redeem1_stk, 0);
    assert.strictEqual(res.redeem2_rsn, 'out_of_stock');
    assert.strictEqual(res.perk_key, 'friday_wfh');
    assert.strictEqual(res.badge_rar, 'legendary');
    assert.strictEqual(res.granted_cnt, 1);
    assert.strictEqual(res.adj_ok, true);
    // 500 GP (task) - 400 GP (reward) + 250 GP (adjust) = 350 GP
    assert.strictEqual(res.final_gp, 350);
    assert.strictEqual(res.final_xp, 150);
    assert.strictEqual(res.kudos_stat, 3);
  });
});
