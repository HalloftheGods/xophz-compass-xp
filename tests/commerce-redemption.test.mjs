/**
 * Phase 5 tests for Xophz_Compass_Xp_Redemption + Commerce_Math redemption math:
 * - Cent-aligned GP quote (never burns fractional leftover GP)
 * - Minimum GP, max order %, and negative GP debt guards
 * - Single-use XPGP voucher minting, customer lock, unused voiding, used-void blocking
 * - Automatic GP restoration on order cancellation & partial/full refunds (capped at 100%)
 * - Native WooCommerce checkout fee redemption commit & cancel restoration
 * - Zero infinite cashback loop (earning only on net remaining subtotal after GP coupon)
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, assert, assertNoEmDashes } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { runPhpJson, lintPhpFile } from '../../xophz-compass/tests/harness/php-executor.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PLUGIN_ROOT = path.join(HERE, '..');
const REDEMPTION_FILE = path.join(PLUGIN_ROOT, 'includes/commerce/class-xophz-compass-xp-redemption.php');
const MATH_FILE = path.join(PLUGIN_ROOT, 'includes/commerce/class-xophz-compass-xp-commerce-math.php');

const HARNESS = `
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['xp_r'] = [
  'options'  => [],
  'usermeta' => [],
  'orders'   => [],
  'coupons'  => [],
  'session'  => [],
  'users'    => [
    42 => (object) [ 'ID' => 42, 'roles' => [ 'customer' ], 'user_email' => 'buyer@example.test' ],
    99 => (object) [ 'ID' => 99, 'roles' => [ 'customer' ], 'user_email' => 'other@example.test' ],
  ],
];

function get_option( $k, $default = false ) { return array_key_exists( $k, $GLOBALS['xp_r']['options'] ) ? $GLOBALS['xp_r']['options'][$k] : $default; }
function update_option( $k, $v ) { $GLOBALS['xp_r']['options'][$k] = $v; return true; }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( $defaults, is_array( $args ) ? $args : [] ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_current_blog_id() { return 1; }
function is_multisite() { return false; }
function apply_filters( $tag, $value, ...$args ) { return $value; }
function do_action( $tag, ...$args ) {}
function get_current_user_id() { return 42; }
function get_user_by( $field, $val ) { return $GLOBALS['xp_r']['users'][(int) $val] ?? false; }
function get_user_meta( $uid, $key = '', $single = false ) {
  $map = $GLOBALS['xp_r']['usermeta'][$uid] ?? [];
  if ( '' === $key ) {
    $out = [];
    foreach ( $map as $k => $v ) { $out[$k] = [ $v ]; }
    return $out;
  }
  if ( ! array_key_exists( $key, $map ) ) { return $single ? '' : []; }
  return $single ? $map[$key] : [ $map[$key] ];
}
function update_user_meta( $uid, $key, $val ) { $GLOBALS['xp_r']['usermeta'][$uid][$key] = $val; return true; }
function wc_get_order( $id ) { return $GLOBALS['xp_r']['orders'][(int) $id] ?? false; }

class WC_Coupon {
  public static $next_id = 1000;
  public $id = 0;
  public $code = '';
  public $discount_type = 'fixed_cart';
  public $amount = '0';
  public $usage_limit = 0;
  public $usage_limit_per_user = 0;
  public $usage_count = 0;
  public $date_expires = null;
  public $description = '';
  public $email_restrictions = [];
  public $meta = [];
  public function __construct( $code = '' ) {
    if ( '' !== (string) $code ) {
      $key = strtoupper( trim( (string) $code ) );
      if ( isset( $GLOBALS['xp_r']['coupons'][$key] ) ) {
        foreach ( get_object_vars( $GLOBALS['xp_r']['coupons'][$key] ) as $k => $v ) { $this->$k = $v; }
      }
    }
  }
  public function get_id() { return $this->id; }
  public function set_code( $c ) { $this->code = strtoupper( (string) $c ); }
  public function set_discount_type( $t ) { $this->discount_type = $t; }
  public function set_amount( $a ) { $this->amount = $a; }
  public function set_usage_limit( $n ) { $this->usage_limit = $n; }
  public function set_usage_limit_per_user( $n ) { $this->usage_limit_per_user = $n; }
  public function set_date_expires( $ts ) { $this->date_expires = $ts; }
  public function set_description( $d ) { $this->description = $d; }
  public function set_email_restrictions( $e ) { $this->email_restrictions = $e; }
  public function get_usage_count() { return $this->usage_count; }
  public function get_meta( $k, $single = true ) { return $this->meta[$k] ?? ''; }
  public function update_meta_data( $k, $v ) { $this->meta[$k] = $v; }
  public function save() {
    if ( ! $this->id ) { $this->id = ++self::$next_id; }
    $GLOBALS['xp_r']['coupons'][$this->code] = clone $this;
    return $this->id;
  }
  public function delete( $force = false ) {
    unset( $GLOBALS['xp_r']['coupons'][$this->code] );
    return true;
  }
}

class Fake_Order {
  public $id; public $customer_id; public $total; public $subtotal; public $discount; public $tax; public $shipping; public $parent_id;
  public $coupons = []; public $meta = []; public $notes = [];
  public function __construct( $id, $cid, $total, $subtotal = null, $discount = 0.0, $coupons = [], $parent_id = 0 ) {
    $this->id = $id; $this->customer_id = $cid; $this->total = $total;
    $this->subtotal = $subtotal ?? $total; $this->discount = $discount;
    $this->tax = 0.0; $this->shipping = 0.0; $this->coupons = $coupons; $this->parent_id = $parent_id;
  }
  public function get_id() { return $this->id; }
  public function get_parent_id() { return $this->parent_id; }
  public function get_customer_id() { return $this->customer_id; }
  public function get_total() { return $this->total; }
  public function get_subtotal() { return $this->subtotal; }
  public function get_discount_total() { return $this->discount; }
  public function get_amount() { return abs( (float) $this->total ); }
  public function get_total_tax() { return $this->tax; }
  public function get_shipping_total() { return $this->shipping; }
  public function get_coupon_codes() { return $this->coupons; }
  public function get_meta( $k, $single = true ) { return $this->meta[$k] ?? ''; }
  public function update_meta_data( $k, $v ) { $this->meta[$k] = $v; }
  public function save_meta_data() {}
  public function add_order_note( $n ) { $this->notes[] = $n; }
}

class Fake_Wc_Session {
  public function get( $k, $d = null ) { return $GLOBALS['xp_r']['session'][$k] ?? $d; }
  public function set( $k, $v ) { $GLOBALS['xp_r']['session'][$k] = $v; }
}
class Fake_Wc_App { public $session; public function __construct() { $this->session = new Fake_Wc_Session(); } }
$GLOBALS['xp_r']['wc'] = new Fake_Wc_App();
function WC() { return $GLOBALS['xp_r']['wc']; }

class Fake_Redeem_Wpdb {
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
      return null;
    }
    return null;
  }
  public function get_var( $q ) {
    $sql = $q['sql']; $args = $q['args'];
    if ( str_contains( $sql, 'COALESCE(SUM(gp_delta), 0)' ) ) {
      $bid = (int) $args[0]; $sid = (string) $args[1]; $st = (string) $args[2];
      $sum = 0;
      foreach ( $this->rows as $r ) {
        if ( (int) $r['blog_id'] === $bid && $r['source_id'] === $sid && $r['source_type'] === $st ) { $sum += (int) $r['gp_delta']; }
      }
      return $sum;
    }
    if ( str_contains( $sql, 'COALESCE(SUM(ap_delta), 0)' ) ) { return 0; }
    return 0;
  }
}

$wpdb = new Fake_Redeem_Wpdb();

require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/commerce/class-xophz-compass-xp-commerce-math.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/ledger/class-xophz-compass-xp-ledger.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-settings.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-players.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/commerce/class-xophz-compass-xp-commerce-bridge.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/commerce/class-xophz-compass-xp-redemption.php';
`;

describe('GP Redemption: lint, hygiene, and pure cent-aligned math', () => {
  it('lints cleanly with zero em dashes', () => {
    lintPhpFile(MATH_FILE);
    lintPhpFile(REDEMPTION_FILE);
    assertNoEmDashes(fs.readFileSync(MATH_FILE, 'utf8'), 'commerce-math.php');
    assertNoEmDashes(fs.readFileSync(REDEMPTION_FILE, 'utf8'), 'redemption.php');
  });

  it('aligns GP to exact cents without burning leftover GP and enforces min/max/debt guards', () => {
    const res = runPhpJson(`${HARNESS}
      $s = Xophz_Compass_Xp_Commerce_Math::default_commerce_settings(); // 5,000 GP = $1.00 (50 GP = 1 cent)
      $cap50 = array_merge( $s, [ 'max_order_redemption_percent' => 50.0 ] );
      echo json_encode([
        'exact'    => Xophz_Compass_Xp_Commerce_Math::calculate_redemption_quote( 12523, 5000, 5023, $s ),
        'debt'     => Xophz_Compass_Xp_Commerce_Math::calculate_redemption_quote( -2000, 5000, null, $s ),
        'belowMin' => Xophz_Compass_Xp_Commerce_Math::calculate_redemption_quote( 4000, 5000, null, $s ),
        'capped50' => Xophz_Compass_Xp_Commerce_Math::calculate_redemption_quote( 500000, 2000, null, $cap50 ),
      ]);`);

    // 5,023 GP requested => $1.00 (100c) credit, charges ONLY 5,000 GP (not 5,023!)
    assert.strictEqual(res.exact.can_redeem, true);
    assert.strictEqual(res.exact.credit_minor, 100);
    assert.strictEqual(res.exact.gp_to_spend, 5000);

    assert.strictEqual(res.debt.can_redeem, false);
    assert.strictEqual(res.debt.reason, 'insufficient_gp');

    assert.strictEqual(res.belowMin.can_redeem, false);
    assert.strictEqual(res.belowMin.reason, 'insufficient_gp');

    // 50% cap on $20 order => max $10.00 (1000c) credit = 50,000 GP
    assert.strictEqual(res.capped50.can_redeem, true);
    assert.strictEqual(res.capped50.credit_minor, 1000);
    assert.strictEqual(res.capped50.gp_to_spend, 50000);
  });
});

describe('GP Redemption: vouchers, unused void, order cancel, and refund restoration', () => {
  it('mints customer-locked voucher, allows unused void, blocks used void, and prevents infinite cashback loop', () => {
    const res = runPhpJson(`${HARNESS}
      Xophz_Compass_Xp_Ledger::record([
        'user_id' => 42, 'source_type' => 'admin', 'source_id' => 'seed:gp',
        'idempotency_key' => 'seed:gp', 'xp_delta' => 0, 'ap_delta' => 0, 'gp_delta' => 25000,
      ]);

      // Mint & void unused voucher -> balance returns to 25,000 GP
      $v1 = Xophz_Compass_Xp_Redemption::mint_voucher( 42, 5000, 10000, 'XPGP-VOID01' );
      $bal_after_v1 = Xophz_Compass_Xp_Players::get_user_stats( 42 )['total_gp'];
      $forbid = Xophz_Compass_Xp_Redemption::void_unused_voucher( 'XPGP-VOID01', 99, false );
      $voided = Xophz_Compass_Xp_Redemption::void_unused_voucher( 'XPGP-VOID01', 42, false );
      $bal_after_void = Xophz_Compass_Xp_Players::get_user_stats( 42 )['total_gp'];

      // Mint voucher #2 ($5.00 = 25,000 GP) and use it on a $25 order -> $20 net total
      $v2 = Xophz_Compass_Xp_Redemption::mint_voucher( 42, 2500, 25000, 'XPGP-USED02' );
      $GLOBALS['xp_r']['coupons']['XPGP-USED02']->usage_count = 1;
      $void_used = Xophz_Compass_Xp_Redemption::void_unused_voucher( 'XPGP-USED02', 42, true );

      $order = new Fake_Order( 801, 42, 20.00, 25.00, 5.00, [ 'XPGP-USED02' ] );
      $GLOBALS['xp_r']['orders'][801] = $order;
      $earned = Xophz_Compass_Xp_Commerce_Bridge::award_order( $order, 'bazaar_pos' );

      // Partial refund of $10 on the $20 net order -> restores 50% of 25,000 GP = 12,500 GP
      $refund = new Fake_Order( 802, 42, -10.00, -10.00, 0.0, [], 801 );
      $GLOBALS['xp_r']['orders'][802] = $refund;
      $rest_partial = Xophz_Compass_Xp_Redemption::restore_on_refund( 802 );

      // Cancel order -> restores remaining 12,500 GP (capped at 100% of 25,000 GP!)
      $rest_cancel = Xophz_Compass_Xp_Redemption::restore_on_cancel( 801 );
      $rest_cancel_dup = Xophz_Compass_Xp_Redemption::restore_on_cancel( 801 );

      echo json_encode([
        'v1_ok'         => $v1['success'],
        'v1_credit'     => $v1['credit_minor'],
        'bal_after_v1'  => $bal_after_v1,
        'forbid'        => $forbid['reason'],
        'voided'        => $voided['success'],
        'bal_after_void'=> $bal_after_void,
        'void_used'     => $void_used['reason'],
        'earned_gp'     => $earned['snapshot']['gp'],
        'rest_partial'  => $rest_partial['gp_restored'],
        'rest_cancel'   => $rest_cancel['gp_restored'],
        'rest_dup'      => $rest_cancel_dup['restored'],
      ]);`);

    assert.strictEqual(res.v1_ok, true);
    assert.strictEqual(res.v1_credit, 200); // 10,000 GP = $2.00
    assert.strictEqual(res.bal_after_v1, 15000);
    assert.strictEqual(res.forbid, 'forbidden');
    assert.strictEqual(res.voided, true);
    assert.strictEqual(res.bal_after_void, 25000);
    assert.strictEqual(res.void_used, 'voucher_already_used');
    // Net $20 remaining after $5 GP voucher => earns 2,000 GP (NOT 2,500 GP!)
    assert.strictEqual(res.earned_gp, 2000);
    assert.strictEqual(res.rest_partial, 12500);
    assert.strictEqual(res.rest_cancel, 12500);
    assert.strictEqual(res.rest_dup, false);
  });

  it('commits native WC checkout session GP redemption and restores on cancel', () => {
    const res = runPhpJson(`${HARNESS}
      Xophz_Compass_Xp_Ledger::record([
        'user_id' => 42, 'source_type' => 'admin', 'source_id' => 'seed:wc',
        'idempotency_key' => 'seed:wc', 'xp_delta' => 0, 'ap_delta' => 0, 'gp_delta' => 15000,
      ]);
      WC()->session->set( Xophz_Compass_Xp_Redemption::SESSION_KEY, 10000 );

      $order = new Fake_Order( 901, 42, 48.00, 50.00, 0.0 );
      $GLOBALS['xp_r']['orders'][901] = $order;

      $svc = new Xophz_Compass_Xp_Redemption();
      $svc->commit_wc_checkout_redemption( $order );
      $after_commit = Xophz_Compass_Xp_Players::get_user_stats( 42 )['total_gp'];
      $session_after = WC()->session->get( Xophz_Compass_Xp_Redemption::SESSION_KEY );

      $restored = Xophz_Compass_Xp_Redemption::restore_on_cancel( 901 );
      $after_cancel = Xophz_Compass_Xp_Players::get_user_stats( 42 )['total_gp'];

      echo json_encode([
        'after_commit'  => $after_commit,
        'session_after' => $session_after,
        'restored_gp'   => $restored['gp_restored'],
        'after_cancel'  => $after_cancel,
      ]);`);

    assert.strictEqual(res.after_commit, 5000);
    assert.strictEqual(res.session_after, 0);
    assert.strictEqual(res.restored_gp, 10000);
    assert.strictEqual(res.after_cancel, 15000);
  });
});
