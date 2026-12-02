/**
 * Integration tests for Xophz_Compass_Xp_Ledger + Xophz_Compass_Xp_Commerce_Bridge:
 * - SQL schema & dbDelta table creation
 * - POS + WooCommerce double-fire deduplication
 * - Standard customer (non-Pro) XP/AP/GP earning
 * - Rolling 30-day AP window & dual-gated boost progression
 * - Partial/full refund clawbacks & cancellation clawbacks (including negative GP debt)
 * - Synced commerce settings read/write
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, assert, assertNoEmDashes } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { runPhpJson, lintPhpFile } from '../../xophz-compass/tests/harness/php-executor.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PLUGIN_ROOT = path.join(HERE, '..');

const FILES_TO_LINT = [
  path.join(PLUGIN_ROOT, 'includes/commerce/class-xophz-compass-xp-commerce-math.php'),
  path.join(PLUGIN_ROOT, 'includes/ledger/class-xophz-compass-xp-ledger.php'),
  path.join(PLUGIN_ROOT, 'includes/commerce/class-xophz-compass-xp-commerce-bridge.php'),
  path.join(PLUGIN_ROOT, 'admin/class-xophz-compass-xp-settings.php'),
  path.join(PLUGIN_ROOT, 'admin/class-xophz-compass-xp-players.php'),
  path.join(PLUGIN_ROOT, 'includes/class-xophz-compass-xp.php'),
  path.join(PLUGIN_ROOT, '../xophz-compass-bazaar/includes/checkout/class-xophz-compass-bazaar-checkout-finalizer.php'),
];

const HARNESS = `
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['xp_test'] = [
  'options'    => [],
  'usermeta'   => [],
  'actions'    => [],
  'orders'     => [],
  'delta'      => [],
  'users'      => [
    42 => (object) [ 'ID' => 42, 'roles' => [ 'customer' ] ],
  ],
];

function get_option( $k, $default = false ) { return array_key_exists( $k, $GLOBALS['xp_test']['options'] ) ? $GLOBALS['xp_test']['options'][$k] : $default; }
function update_option( $k, $v ) { $GLOBALS['xp_test']['options'][$k] = $v; return true; }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( $defaults, is_array( $args ) ? $args : [] ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_current_blog_id() { return 1; }
function is_multisite() { return false; }
function dbDelta( $sql ) { $GLOBALS['xp_test']['delta'][] = $sql; return []; }
function apply_filters( $tag, $value, ...$args ) { return $value; }
function do_action( $tag, ...$args ) { $GLOBALS['xp_test']['actions'][] = [ $tag, $args ]; }
function get_user_by( $field, $val ) { return $GLOBALS['xp_test']['users'][(int) $val] ?? false; }
function get_user_meta( $uid, $key = '', $single = false ) {
  $map = $GLOBALS['xp_test']['usermeta'][$uid] ?? [];
  if ( '' === $key ) {
    $out = [];
    foreach ( $map as $k => $v ) { $out[$k] = [ $v ]; }
    return $out;
  }
  if ( ! array_key_exists( $key, $map ) ) { return $single ? '' : []; }
  return $single ? $map[$key] : [ $map[$key] ];
}
function update_user_meta( $uid, $key, $val ) { $GLOBALS['xp_test']['usermeta'][$uid][$key] = $val; return true; }
function wc_get_order( $id ) { return $GLOBALS['xp_test']['orders'][(int) $id] ?? false; }

class Fake_Wc_Order {
  public $id;
  public $customer_id;
  public $total;
  public $tax;
  public $shipping;
  public $parent_id;
  public $meta = [];
  public $notes = [];
  public function __construct( $id, $customer_id, $total, $tax = 0.0, $shipping = 0.0, $parent_id = 0 ) {
    $this->id = $id; $this->customer_id = $customer_id;
    $this->total = $total; $this->tax = $tax; $this->shipping = $shipping; $this->parent_id = $parent_id;
  }
  public function get_id() { return $this->id; }
  public function get_parent_id() { return $this->parent_id; }
  public function get_customer_id() { return $this->customer_id; }
  public function get_total() { return $this->total; }
  public function get_amount() { return abs( (float) $this->total ); }
  public function get_total_tax() { return $this->tax; }
  public function get_shipping_total() { return $this->shipping; }
  public function get_meta( $k, $single = true ) { return $this->meta[$k] ?? ''; }
  public function update_meta_data( $k, $v ) { $this->meta[$k] = $v; }
  public function save_meta_data() {}
  public function add_order_note( $n ) { $this->notes[] = $n; }
}

class Fake_Ledger_Wpdb {
  public $prefix = 'wp_';
  public $usermeta = 'wp_usermeta';
  public $insert_id = 0;
  public $rows = [];
  public function get_charset_collate() { return 'DEFAULT CHARSET=utf8mb4'; }
  public function prepare( $sql, ...$args ) {
    return [ 'sql' => $sql, 'args' => $args ];
  }
  public function insert( $table, $data ) {
    foreach ( $this->rows as $r ) {
      if ( $r['idempotency_key'] === $data['idempotency_key'] ) { return false; }
    }
    $this->insert_id++;
    $data['id'] = $this->insert_id;
    $this->rows[] = $data;
    return 1;
  }
  public function get_row( $q, $output = ARRAY_A ) {
    $sql = $q['sql']; $args = $q['args'];
    if ( str_contains( $sql, 'WHERE idempotency_key =' ) ) {
      foreach ( $this->rows as $r ) {
        if ( $r['idempotency_key'] === $args[0] ) { return $r; }
      }
      return null;
    }
    if ( str_contains( $sql, 'SUM(xp_delta)' ) ) {
      $blog_id = (int) $args[0]; $source_id = (string) $args[1]; $types = array_slice( $args, 2 );
      $xp = 0; $ap = 0; $gp = 0;
      foreach ( $this->rows as $r ) {
        if ( (int) $r['blog_id'] === $blog_id && $r['source_id'] === $source_id && in_array( $r['source_type'], $types, true ) ) {
          $xp += (int) $r['xp_delta']; $ap += (int) $r['ap_delta']; $gp += (int) $r['gp_delta'];
        }
      }
      return [ 'xp_sum' => $xp, 'ap_sum' => $ap, 'gp_sum' => $gp ];
    }
    if ( str_contains( $sql, 'ORDER BY created_at ASC LIMIT 1' ) ) {
      $uid = (int) $args[0]; $bid = (int) $args[1]; $cutoff = (string) $args[2];
      $matched = array_values( array_filter( $this->rows, fn( $r ) =>
        (int) $r['user_id'] === $uid && (int) $r['blog_id'] === $bid && (int) $r['ap_delta'] > 0 && $r['created_at'] >= $cutoff
      ) );
      usort( $matched, fn( $a, $b ) => strcmp( $a['created_at'], $b['created_at'] ) );
      return $matched[0] ?? null;
    }
    return null;
  }
  public function get_var( $q ) {
    if ( is_string( $q ) && str_contains( $q, 'SHOW TABLES LIKE' ) ) {
      return $this->prefix . 'xp_ledger';
    }
    $sql = $q['sql']; $args = $q['args'];
    if ( str_contains( $sql, 'COALESCE(SUM(ap_delta), 0)' ) ) {
      $uid = (int) $args[0]; $bid = (int) $args[1]; $cutoff = (string) $args[2];
      $sum = 0;
      foreach ( $this->rows as $r ) {
        if ( (int) $r['user_id'] === $uid && (int) $r['blog_id'] === $bid && $r['created_at'] >= $cutoff ) {
          $sum += (int) $r['ap_delta'];
        }
      }
      return $sum;
    }
    return 0;
  }
}

$wpdb = new Fake_Ledger_Wpdb();

require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/commerce/class-xophz-compass-xp-commerce-math.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/ledger/class-xophz-compass-xp-ledger.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-settings.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-players.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/commerce/class-xophz-compass-xp-commerce-bridge.php';
`;

describe('Commerce bridge: PHP lint & hygiene', () => {
  it('lints all new and modified PHP files cleanly with zero em dashes', () => {
    for (const file of FILES_TO_LINT) {
      lintPhpFile(file);
      assertNoEmDashes(fs.readFileSync(file, 'utf8'), path.basename(file));
    }
  });
});

describe('Commerce bridge: schema, deduplication, and standard customers', () => {
  it('installs xp_ledger table via dbDelta with unique idempotency key and window index', () => {
    const res = runPhpJson(`${HARNESS}
      $ledger = new Xophz_Compass_Xp_Ledger();
      $ledger->maybe_install();
      echo json_encode([
        'version' => get_option( Xophz_Compass_Xp_Ledger::OPTION ),
        'sql'     => $GLOBALS['xp_test']['delta'][0] ?? '',
      ]);`);
    assert.strictEqual(res.version, '1');
    assert.ok(res.sql.includes('CREATE TABLE wp_xp_ledger'));
    assert.ok(res.sql.includes('UNIQUE KEY uq_idempotency (idempotency_key)'));
    assert.ok(res.sql.includes('KEY idx_user_window (user_id, blog_id, created_at)'));
  });

  it('awards a standard WooCommerce customer excluding tax/shipping and deduplicates POS + WC fires', () => {
    const res = runPhpJson(`${HARNESS}
      $order = new Fake_Wc_Order( 101, 42, 60.00, 5.00, 5.00 ); // $50 eligible subtotal
      $GLOBALS['xp_test']['orders'][101] = $order;
      $now = 1796000000;

      $first  = Xophz_Compass_Xp_Commerce_Bridge::award_order( $order, 'bazaar_pos', $now );
      $second = Xophz_Compass_Xp_Commerce_Bridge::award_order( $order, 'woocommerce', $now + 5 );
      $stats  = Xophz_Compass_Xp_Players::get_user_stats( 42 );

      echo json_encode([
        'first_awarded'   => $first['awarded'],
        'second_awarded'  => $second['awarded'],
        'second_dup'      => $second['duplicate'] ?? false,
        'snapshot'        => $first['snapshot'],
        'total_gp'        => $stats['total_gp'],
        'total_xp'        => $stats['total_xp'],
        'total_ap'        => $stats['total_ap'],
        'notes'           => $order->notes,
        'ledger_rows'     => count( $wpdb->rows ),
      ]);`);

    assert.strictEqual(res.first_awarded, true);
    assert.strictEqual(res.second_awarded, false);
    assert.strictEqual(res.second_dup, true);
    assert.strictEqual(res.ledger_rows, 1);
    assert.strictEqual(res.total_gp, 5000);
    assert.strictEqual(res.total_xp, 500);
    assert.strictEqual(res.total_ap, 50);
    assert.strictEqual(res.snapshot.cashback_percent, 2);
    assert.ok(res.notes[0].includes('+5000 GP'));
  });

  it('skips guest orders cleanly and adds a single skip note', () => {
    const res = runPhpJson(`${HARNESS}
      $guest = new Fake_Wc_Order( 102, 0, 25.00 );
      $r1 = Xophz_Compass_Xp_Commerce_Bridge::award_order( $guest, 'bazaar_pos' );
      $r2 = Xophz_Compass_Xp_Commerce_Bridge::award_order( $guest, 'woocommerce' );
      echo json_encode([ 'r1' => $r1, 'r2' => $r2, 'notes' => $guest->notes ]);`);
    assert.strictEqual(res.r1.awarded, false);
    assert.strictEqual(res.r1.reason, 'guest_order');
    assert.strictEqual(res.notes.length, 1);
  });
});

describe('Commerce bridge: rolling AP boost tiers and refund/cancel clawbacks', () => {
  it('applies Bronze/Gold boost only when both XP level and rolling 30-day AP qualify, then expires old AP', () => {
    const res = runPhpJson(`${HARNESS}
      $now = 1796000000;
      // Seed customer 42 to Level 10 (16,200 XP) and 150 AP 10 days ago
      Xophz_Compass_Xp_Ledger::record([
        'user_id' => 42, 'source_type' => 'admin', 'source_id' => 'seed:1',
        'idempotency_key' => 'seed:1', 'xp_delta' => 17000, 'ap_delta' => 150, 'gp_delta' => 0,
        'created_at' => gmdate( 'Y-m-d H:i:s', $now - (10 * 86400) ),
      ]);

      $order_boosted = new Fake_Wc_Order( 201, 42, 50.00 );
      $GLOBALS['xp_test']['orders'][201] = $order_boosted;
      $r_boosted = Xophz_Compass_Xp_Commerce_Bridge::award_order( $order_boosted, 'bazaar_pos', $now );

      // 35 days later: all prior AP has rolled out of the 30-day window -> drops back to Base 2%
      $order_expired = new Fake_Wc_Order( 202, 42, 50.00 );
      $GLOBALS['xp_test']['orders'][202] = $order_expired;
      $r_expired = Xophz_Compass_Xp_Commerce_Bridge::award_order( $order_expired, 'bazaar_pos', $now + (35 * 86400) );

      $loyalty_active = Xophz_Compass_Xp_Commerce_Bridge::get_player_loyalty_summary( 42, 1, $now );

      echo json_encode([
        'boosted' => $r_boosted['snapshot'],
        'expired' => $r_expired['snapshot'],
        'loyalty_active' => $loyalty_active,
      ]);`);

    assert.strictEqual(res.boosted.tier_label, 'Gold Boost');
    assert.strictEqual(res.boosted.cashback_percent, 5);
    assert.strictEqual(res.boosted.gp, 12500);

    assert.strictEqual(res.expired.tier_label, 'Base');
    assert.strictEqual(res.expired.cashback_percent, 2);
    assert.strictEqual(res.expired.gp, 5000);

    assert.strictEqual(res.loyalty_active.active_tier.label, 'Gold Boost');
    assert.strictEqual(res.loyalty_active.next_ap_expiry.days_remaining, 20);
  });

  it('proportionally claws back partial refunds, allows GP debt if already spent, and finishes remaining on cancel', () => {
    const res = runPhpJson(`${HARNESS}
      $now = 1796000000;
      $order = new Fake_Wc_Order( 301, 42, 108.00, 8.00, 0.00 ); // $100 eligible
      $GLOBALS['xp_test']['orders'][301] = $order;
      Xophz_Compass_Xp_Commerce_Bridge::award_order( $order, 'bazaar_pos', $now );

      // Simulate customer spending 9,000 GP before refunding
      Xophz_Compass_Xp_Ledger::record([
        'user_id' => 42, 'source_type' => 'redemption', 'source_id' => 'redeem:1',
        'idempotency_key' => 'redeem:1', 'xp_delta' => 0, 'ap_delta' => 0, 'gp_delta' => -9000,
        'created_at' => gmdate( 'Y-m-d H:i:s', $now + 10 ),
      ]);

      // Partial refund of $40 (+ $3.20 tax)
      $refund = new Fake_Wc_Order( 302, 42, -43.20, -3.20, 0.00, 301 );
      $GLOBALS['xp_test']['orders'][302] = $refund;
      $c1 = Xophz_Compass_Xp_Commerce_Bridge::clawback_refund( 302, [], $now + 20 );
      $c1_dup = Xophz_Compass_Xp_Commerce_Bridge::clawback_refund( 302, [], $now + 25 );

      // Cancel order -> claws back remaining $60 worth
      $c2 = Xophz_Compass_Xp_Commerce_Bridge::clawback_cancellation( 301, $now + 30 );
      $stats = Xophz_Compass_Xp_Players::get_user_stats( 42 );
      $active_ap = Xophz_Compass_Xp_Ledger::get_user_ap_in_window( 42, 30 * 86400, 1, $now + 40 );

      echo json_encode([
        'c1' => $c1['clawback'],
        'c1_dup' => $c1_dup['duplicate'] ?? false,
        'c2' => $c2['clawback'],
        'final_gp' => $stats['total_gp'],
        'final_xp' => $stats['total_xp'],
        'final_ap_window' => $active_ap,
      ]);`);

    assert.strictEqual(res.c1.gp, 4000);
    assert.strictEqual(res.c1.xp, 400);
    assert.strictEqual(res.c1.ap, 40);
    assert.strictEqual(res.c1_dup, true);

    assert.strictEqual(res.c2.gp, 6000);
    assert.strictEqual(res.c2.xp, 600);
    assert.strictEqual(res.c2.ap, 60);

    // Earned 10,000 GP, spent 9,000 GP, clawed back 10,000 GP => -9,000 GP debt
    assert.strictEqual(res.final_gp, -9000);
    assert.strictEqual(res.final_xp, 0);
    assert.strictEqual(res.final_ap_window, 0);
  });
});
