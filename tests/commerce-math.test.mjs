/**
 * Pure PHP unit tests for Xophz_Compass_Xp_Commerce_Math:
 * 2.0% default base cashback, dual-gated (XP Level + rolling AP) boost tiers,
 * order reward math, partial/sequential refund clawbacks, and settings sanitization.
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, assert, assertNoEmDashes } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { runPhpJson, lintPhpFile } from '../../xophz-compass/tests/harness/php-executor.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const MATH_FILE = path.join(HERE, '../includes/commerce/class-xophz-compass-xp-commerce-math.php');
const MATH_REQ = "require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/commerce/class-xophz-compass-xp-commerce-math.php';\n";
const CLS = 'Xophz_Compass_Xp_Commerce_Math';

describe('Commerce math: hygiene and defaults', () => {
  it('passes PHP lint and has zero em dashes', () => {
    lintPhpFile(MATH_FILE);
    assertNoEmDashes(fs.readFileSync(MATH_FILE, 'utf8'), 'commerce-math.php');
  });

  it('defaults to 2.0% base cashback, 1 GP/cent, 10 XP/$1, 1 AP/$1, and 5,000 GP per $1 credit', () => {
    const res = runPhpJson(`${MATH_REQ}
      $d = ${CLS}::default_commerce_settings();
      echo json_encode([
        'enabled' => $d['enabled'],
        'allow_standard_customers' => $d['allow_standard_customers'],
        'gp_per_cent' => $d['gp_per_cent'],
        'base_cashback_percent' => $d['base_cashback_percent'],
        'xp_per_dollar' => $d['xp_per_dollar'],
        'ap_per_dollar' => $d['ap_per_dollar'],
        'gp_per_dollar_credit' => ${CLS}::gp_per_dollar_credit($d),
        'credit_for_5000_gp' => ${CLS}::gp_to_credit_minor(5000, $d),
        'tier_count' => count($d['boost_tiers']),
      ]);`);
    assert.deepStrictEqual(res, {
      enabled: true,
      allow_standard_customers: true,
      gp_per_cent: 1,
      base_cashback_percent: 2,
      xp_per_dollar: 10,
      ap_per_dollar: 1,
      gp_per_dollar_credit: 5000,
      credit_for_5000_gp: 100,
      tier_count: 3,
    });
  });
});

describe('Commerce math: dual-gate (XP level + rolling AP) boost tiers', () => {
  it('blocks day-one AP farming when XP level is too low, and drops dormant veterans when AP lapses', () => {
    const res = runPhpJson(`${MATH_REQ}
      $d = ${CLS}::default_commerce_settings();
      echo json_encode([
        'new_player_base'      => ${CLS}::resolve_boost_tier(1, 0, $d),
        'low_level_high_ap'    => ${CLS}::resolve_boost_tier(1, 500, $d),
        'high_level_zero_ap'   => ${CLS}::resolve_boost_tier(12, 0, $d),
        'bronze_exact'         => ${CLS}::resolve_boost_tier(3, 50, $d),
        'silver_exact'         => ${CLS}::resolve_boost_tier(5, 100, $d),
        'gold_exact'           => ${CLS}::resolve_boost_tier(10, 150, $d),
        'gold_level_silver_ap' => ${CLS}::resolve_boost_tier(10, 100, $d),
      ]);`);

    assert.strictEqual(res.new_player_base.label, 'Base');
    assert.strictEqual(res.new_player_base.multiplier, 1);

    // High AP without XP level stays at Base (anti-gaming!)
    assert.strictEqual(res.low_level_high_ap.label, 'Base');
    assert.strictEqual(res.low_level_high_ap.cashback_percent, 2);
    assert.strictEqual(res.low_level_high_ap.next_tier.level_needed, 2);
    assert.strictEqual(res.low_level_high_ap.next_tier.ap_needed, 0);

    // High XP level without active rolling AP drops back to Base (retention!)
    assert.strictEqual(res.high_level_zero_ap.label, 'Base');
    assert.strictEqual(res.high_level_zero_ap.cashback_percent, 2);
    assert.strictEqual(res.high_level_zero_ap.next_tier.level_needed, 0);
    assert.strictEqual(res.high_level_zero_ap.next_tier.ap_needed, 50);

    assert.strictEqual(res.bronze_exact.label, 'Bronze Boost');
    assert.strictEqual(res.bronze_exact.multiplier, 1.5);

    assert.strictEqual(res.silver_exact.label, 'Silver Boost');
    assert.strictEqual(res.silver_exact.multiplier, 2);

    assert.strictEqual(res.gold_exact.label, 'Gold Boost');
    assert.strictEqual(res.gold_exact.cashback_percent, 5);
    assert.strictEqual(res.gold_exact.multiplier, 2.5);
    assert.strictEqual(res.gold_exact.next_tier, null);

    // Lv 10 veteran with 100 AP qualifies for Silver (4%), needs 50 more AP for Gold (5%)
    assert.strictEqual(res.gold_level_silver_ap.label, 'Silver Boost');
    assert.strictEqual(res.gold_level_silver_ap.next_tier.label, 'Gold Boost');
    assert.strictEqual(res.gold_level_silver_ap.next_tier.ap_needed, 50);
  });
});

describe('Commerce math: order rewards and refund clawbacks', () => {
  it('computes exact GP, XP, AP and credit value on $50 order for base vs Gold Boost', () => {
    const res = runPhpJson(`${MATH_REQ}
      $d = ${CLS}::default_commerce_settings();
      echo json_encode([
        'base' => ${CLS}::calculate_order_rewards(5000, 1, 0, $d),
        'gold' => ${CLS}::calculate_order_rewards(5000, 10, 150, $d),
        'zero' => ${CLS}::calculate_order_rewards(0, 10, 150, $d),
      ]);`);

    assert.deepStrictEqual(res.base, {
      eligible_minor: 5000,
      gp: 5000,
      xp: 500,
      ap: 50,
      cashback_percent: 2,
      multiplier: 1,
      tier_label: 'Base',
      gp_value_minor: 100, // $1.00 = 2.0% of $50
    });

    assert.deepStrictEqual(res.gold, {
      eligible_minor: 5000,
      gp: 12500,
      xp: 500,
      ap: 50,
      cashback_percent: 5,
      multiplier: 2.5,
      tier_label: 'Gold Boost',
      gp_value_minor: 250, // $2.50 = 5.0% of $50
    });

    assert.strictEqual(res.zero.gp, 0);
    assert.strictEqual(res.zero.xp, 0);
    assert.strictEqual(res.zero.ap, 0);
  });

  it('caps cumulative sequential partial refunds so clawbacks never exceed original award', () => {
    const res = runPhpJson(`${MATH_REQ}
      $orig = ['gp' => 5000, 'xp' => 500, 'ap' => 50];
      $r1 = ${CLS}::calculate_refund_clawback(2000, 5000, $orig, []);
      $r2 = ${CLS}::calculate_refund_clawback(2000, 5000, $orig, $r1);
      $already = ['gp' => $r1['gp'] + $r2['gp'], 'xp' => $r1['xp'] + $r2['xp'], 'ap' => $r1['ap'] + $r2['ap']];
      $r3 = ${CLS}::calculate_refund_clawback(2000, 5000, $orig, $already);
      $rem = ${CLS}::calculate_remaining_clawback($orig, ['gp' => $already['gp'] + $r3['gp'], 'xp' => $already['xp'] + $r3['xp'], 'ap' => $already['ap'] + $r3['ap']]);
      echo json_encode(['r1' => $r1, 'r2' => $r2, 'r3' => $r3, 'rem' => $rem]);`);

    assert.strictEqual(res.r1.gp, 2000);
    assert.strictEqual(res.r1.xp, 200);
    assert.strictEqual(res.r1.ap, 20);

    assert.strictEqual(res.r2.gp, 2000);
    // Third $20 refund on a $50 order only claws back the remaining $10 worth!
    assert.strictEqual(res.r3.gp, 1000);
    assert.strictEqual(res.r3.xp, 100);
    assert.strictEqual(res.r3.ap, 10);
    assert.deepStrictEqual(res.rem, { gp: 0, xp: 0, ap: 0 });
  });
});
