/**
 * Tests for Phase 3: Xophz_Compass_Xp_Action_Rules, Xophz_Compass_Xp_Triggers,
 * and Xophz_Compass_Xp_Referrals.
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, assert, assertNoEmDashes } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { runPhpJson, lintPhpFile } from '../../xophz-compass/tests/harness/php-executor.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PLUGIN_ROOT = path.join(HERE, '..');

const FILES = [
  path.join(PLUGIN_ROOT, 'includes/triggers/class-xophz-compass-xp-action-rules.php'),
  path.join(PLUGIN_ROOT, 'includes/triggers/class-xophz-compass-xp-triggers.php'),
  path.join(PLUGIN_ROOT, 'includes/triggers/class-xophz-compass-xp-referrals.php'),
];

const HARNESS = `
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['xp_t'] = [
  'options'      => [],
  'usermeta'     => [],
  'commentmeta'  => [],
  'post_types'   => [ 500 => 'post', 600 => 'product' ],
  'bought'       => [],
  'users'        => [
    10 => (object) [ 'ID' => 10, 'roles' => [ 'customer' ], 'user_email' => 'alice@example.test' ],
    20 => (object) [ 'ID' => 20, 'roles' => [ 'customer' ], 'user_email' => 'bob@example.test' ],
    21 => (object) [ 'ID' => 21, 'roles' => [ 'customer' ], 'user_email' => 'ALICE@example.test' ],
  ],
];

function get_option( $k, $default = false ) { return array_key_exists( $k, $GLOBALS['xp_t']['options'] ) ? $GLOBALS['xp_t']['options'][$k] : $default; }
function update_option( $k, $v ) { $GLOBALS['xp_t']['options'][$k] = $v; return true; }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( $defaults, is_array( $args ) ? $args : [] ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_current_blog_id() { return 1; }
function is_multisite() { return false; }
function apply_filters( $tag, $value, ...$args ) { return $value; }
function do_action( $tag, ...$args ) {}
function get_user_by( $field, $val ) { return $GLOBALS['xp_t']['users'][(int) $val] ?? false; }
function get_post_type( $id ) { return $GLOBALS['xp_t']['post_types'][(int) $id] ?? 'post'; }
function wc_customer_bought_product( $email, $uid, $pid ) { return ! empty( $GLOBALS['xp_t']['bought']["{$uid}:{$pid}"] ); }
function get_user_meta( $uid, $key = '', $single = false ) {
  $map = $GLOBALS['xp_t']['usermeta'][$uid] ?? [];
  if ( '' === $key ) {
    $out = [];
    foreach ( $map as $k => $v ) { $out[$k] = [ $v ]; }
    return $out;
  }
  if ( ! array_key_exists( $key, $map ) ) { return $single ? '' : []; }
  return $single ? $map[$key] : [ $map[$key] ];
}
function update_user_meta( $uid, $key, $val ) { $GLOBALS['xp_t']['usermeta'][$uid][$key] = $val; return true; }
function get_comment_meta( $cid, $key, $single = false ) {
  $val = $GLOBALS['xp_t']['commentmeta'][$cid][$key] ?? '';
  return $single ? $val : [ $val ];
}
function update_comment_meta( $cid, $key, $val ) { $GLOBALS['xp_t']['commentmeta'][$cid][$key] = $val; return true; }
function get_users( $args ) {
  $mk = $args['meta_key'] ?? ''; $mv = $args['meta_value'] ?? '';
  $found = [];
  foreach ( $GLOBALS['xp_t']['usermeta'] as $uid => $meta ) {
    if ( isset( $meta[$mk] ) && (string) $meta[$mk] === (string) $mv ) { $found[] = (int) $uid; }
  }
  return $found;
}

class Fake_Trigger_Wpdb {
  public $prefix = 'wp_';
  public $insert_id = 0;
  public $rows = [];
  public function prepare( $sql, ...$args ) { return [ 'sql' => $sql, 'args' => $args ]; }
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
      $bid = (int) $args[0]; $sid = (string) $args[1]; $types = array_slice( $args, 2 );
      $xp = 0; $ap = 0; $gp = 0;
      foreach ( $this->rows as $r ) {
        if ( (int) $r['blog_id'] === $bid && $r['source_id'] === $sid && in_array( $r['source_type'], $types, true ) ) {
          $xp += (int) $r['xp_delta']; $ap += (int) $r['ap_delta']; $gp += (int) $r['gp_delta'];
        }
      }
      return [ 'xp_sum' => $xp, 'ap_sum' => $ap, 'gp_sum' => $gp ];
    }
    return null;
  }
  public function get_var( $q ) {
    $sql = $q['sql']; $args = $q['args'];
    if ( str_contains( $sql, 'SELECT COUNT(*)' ) ) {
      $uid = (int) $args[0]; $bid = (int) $args[1]; $st = (string) $args[2];
      $prefix = rtrim( (string) $args[3], '%' );
      $cutoff = $args[4] ?? null;
      $count = 0;
      foreach ( $this->rows as $r ) {
        if ( (int) $r['user_id'] !== $uid || (int) $r['blog_id'] !== $bid || $r['source_type'] !== $st ) { continue; }
        if ( ! str_starts_with( (string) $r['source_id'], $prefix ) ) { continue; }
        if ( null !== $cutoff && $r['created_at'] < $cutoff ) { continue; }
        $count++;
      }
      return $count;
    }
    return 0;
  }
}

$wpdb = new Fake_Trigger_Wpdb();

require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/commerce/class-xophz-compass-xp-commerce-math.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/triggers/class-xophz-compass-xp-action-rules.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/ledger/class-xophz-compass-xp-ledger.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-settings.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/admin/class-xophz-compass-xp-players.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/triggers/class-xophz-compass-xp-triggers.php';
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/triggers/class-xophz-compass-xp-referrals.php';
`;

describe('Triggers & Referrals: PHP lint and hygiene', () => {
  it('lints cleanly with zero em dashes', () => {
    for (const file of FILES) {
      lintPhpFile(file);
      assertNoEmDashes(fs.readFileSync(file, 'utf8'), path.basename(file));
    }
  });
});

describe('Site Action Triggers: signup, newsletter, comments, and verified reviews', () => {
  it('enforces once_lifetime on newsletter and weekly cap of 3 on comments with spam clawback', () => {
    const res = runPhpJson(`${HARNESS}
      $now = 1796000000;
      $n1 = Xophz_Compass_Xp_Triggers::award_action('newsletter_signup', 10, 'email_optin', [], $now);
      $n2 = Xophz_Compass_Xp_Triggers::award_action('newsletter_signup', 10, 'resubscribe', [], $now + 10);

      $c1 = Xophz_Compass_Xp_Triggers::process_approved_comment((object)['comment_ID'=>1,'user_id'=>10,'comment_post_ID'=>500,'comment_type'=>'comment'], $now);
      $c2 = Xophz_Compass_Xp_Triggers::process_approved_comment((object)['comment_ID'=>2,'user_id'=>10,'comment_post_ID'=>500,'comment_type'=>'comment'], $now + 60);
      $c3 = Xophz_Compass_Xp_Triggers::process_approved_comment((object)['comment_ID'=>3,'user_id'=>10,'comment_post_ID'=>500,'comment_type'=>'comment'], $now + 120);
      $c4 = Xophz_Compass_Xp_Triggers::process_approved_comment((object)['comment_ID'=>4,'user_id'=>10,'comment_post_ID'=>500,'comment_type'=>'comment'], $now + 180);

      $claw = Xophz_Compass_Xp_Triggers::clawback_comment_reward(2, 'spam', $now + 240);
      $stats = Xophz_Compass_Xp_Players::get_user_stats(10);

      echo json_encode([
        'n1' => $n1['awarded'],
        'n2_reason' => $n2['reason'],
        'comments' => [$c1['awarded'], $c2['awarded'], $c3['awarded'], $c4['awarded']],
        'c4_reason' => $c4['reason'],
        'clawed' => $claw['clawed_back'],
        'gp' => $stats['total_gp'],
        'xp' => $stats['total_xp'],
      ]);`);

    assert.strictEqual(res.n1, true);
    assert.strictEqual(res.n2_reason, 'rate_limited');
    assert.deepStrictEqual(res.comments, [true, true, true, false]);
    assert.strictEqual(res.c4_reason, 'rate_limited');
    assert.strictEqual(res.clawed, true);
    // Newsletter 500 GP + 3 comments (150 GP) - 1 spam clawback (50 GP) = 600 GP
    assert.strictEqual(res.gp, 600);
    // Newsletter 150 XP + 3 comments (75 XP) - 1 spam clawback (25 XP) = 200 XP
    assert.strictEqual(res.xp, 200);
  });

  it('requires verified purchase for product reviews and awards only once per product', () => {
    const res = runPhpJson(`${HARNESS}
      $rev1 = (object)['comment_ID'=>11,'user_id'=>10,'comment_post_ID'=>600,'comment_type'=>'review','comment_author_email'=>'alice@example.test'];
      $unverified = Xophz_Compass_Xp_Triggers::process_approved_comment($rev1);

      $GLOBALS['xp_t']['bought']['10:600'] = true;
      $verified1 = Xophz_Compass_Xp_Triggers::process_approved_comment($rev1);
      $rev2 = (object)['comment_ID'=>12,'user_id'=>10,'comment_post_ID'=>600,'comment_type'=>'review','comment_author_email'=>'alice@example.test'];
      $verified2 = Xophz_Compass_Xp_Triggers::process_approved_comment($rev2);

      echo json_encode(['unverified' => $unverified['reason'], 'v1' => $verified1['awarded'], 'v2_dup' => $verified2['duplicate'] ?? false]);`);

    assert.strictEqual(res.unverified, 'unverified_owner');
    assert.strictEqual(res.v1, true);
    assert.strictEqual(res.v2_dup, true);
  });
});

describe('Referral Engine: attribution, self-referral guard, first-order payout, and clawback', () => {
  it('blocks self-referral by ID or matching email, pays both sides on first qualifying order, and claws back on cancel', () => {
    const res = runPhpJson(`${HARNESS}
      $code = Xophz_Compass_Xp_Referrals::get_or_create_code(10);
      $self_id    = Xophz_Compass_Xp_Referrals::attach_referrer(10, $code);
      $self_email = Xophz_Compass_Xp_Referrals::attach_referrer(21, $code);
      $valid      = Xophz_Compass_Xp_Referrals::attach_referrer(20, $code);

      // Order under $10 minimum does not pay referral
      $too_small = Xophz_Compass_Xp_Referrals::process_first_order_referral(501, 20, 500);
      // Qualifying $50 first order pays both Alice (10) and Bob (20)
      $paid      = Xophz_Compass_Xp_Referrals::process_first_order_referral(502, 20, 5000);
      // Second order does not re-pay
      $second    = Xophz_Compass_Xp_Referrals::process_first_order_referral(503, 20, 5000);

      $alice_before = Xophz_Compass_Xp_Players::get_user_stats(10);
      $bob_before   = Xophz_Compass_Xp_Players::get_user_stats(20);

      // Cancel order 502 -> claws back both payouts
      $claw = Xophz_Compass_Xp_Referrals::maybe_clawback_referral_for_order(502, 20, 'cancel');
      $alice_after = Xophz_Compass_Xp_Players::get_user_stats(10);
      $bob_after   = Xophz_Compass_Xp_Players::get_user_stats(20);

      echo json_encode([
        'code'         => $code,
        'self_id'      => $self_id['reason'],
        'self_email'   => $self_email['reason'],
        'valid'        => $valid['attached'],
        'too_small'    => $too_small['reason'],
        'paid'         => $paid['paid'],
        'second'       => $second['reason'],
        'alice_before' => ['gp' => $alice_before['total_gp'], 'xp' => $alice_before['total_xp'], 'ap' => $alice_before['total_ap']],
        'bob_before'   => ['gp' => $bob_before['total_gp'], 'xp' => $bob_before['total_xp'], 'ap' => $bob_before['total_ap']],
        'clawed'       => $claw['clawed_back'],
        'alice_after'  => $alice_after['total_gp'],
        'bob_after'    => $bob_after['total_gp'],
      ]);`);

    assert.ok(res.code.startsWith('XP'));
    assert.strictEqual(res.self_id, 'self_referral_blocked');
    assert.strictEqual(res.self_email, 'self_referral_blocked');
    assert.strictEqual(res.valid, true);
    assert.strictEqual(res.too_small, 'below_min_order');
    assert.strictEqual(res.paid, true);
    assert.strictEqual(res.second, 'already_paid');
    assert.deepStrictEqual(res.alice_before, { gp: 1000, xp: 250, ap: 50 });
    assert.deepStrictEqual(res.bob_before, { gp: 500, xp: 100, ap: 25 });
    assert.strictEqual(res.clawed, true);
    assert.strictEqual(res.alice_after, 0);
    assert.strictEqual(res.bob_after, 0);
  });
});
