/**
 * #8097: fixed Quest sizes, the daily Quest XP limit, once-a-day check-in XP, the paid-plan rule and
 * the schema 3 to 5 upgrade. Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/hog-rewards.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}
  $res     = array();
  $ledger  = Xophz_Compass_Xp_Ledger::table_name();
  $rewards = class_exists( 'Xophz_Compass_Xp_Hog_Rewards' ) ? 'Xophz_Compass_Xp_Hog_Rewards' : null;
  $people  = array();
  $person  = function ( $name ) use ( $mk, &$people ) { return $people[] = $mk( $name ); };
  // Settings are filtered for this process only, so the site's own are never touched.
  $customers_earn = true;
  add_filter( 'option_xp_system_settings', function ( $s ) use ( &$customers_earn ) {
    $s = is_array( $s ) ? $s : array();
    $s['commerce'] = array_merge( (array) ( $s['commerce'] ?? array() ), array( 'allow_standard_customers' => $customers_earn ) );
    return $s;
  } );
  add_filter( 'default_option_xp_system_settings', function () use ( &$customers_earn ) { return array( 'commerce' => array( 'allow_standard_customers' => $customers_earn ) ); } );

  $paid = function ( $user, $source = 'hog_sprint_quest' ) use ( $wpdb, $ledger ) {
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT xp_delta, ap_delta FROM {$ledger} WHERE user_id = %d AND source_type = %s ORDER BY id", $user, $source ), ARRAY_N );
    return array_map( function ( $r ) { return array_map( 'intval', $r ); }, $rows );
  };
  $worth = function ( $q ) { return array( $q['size'] ?? null, $q['xp_value'], $q['ap_cost'] ); };

  try {
    // Routes: sizes decide what a Quest is worth.
    $lead   = $person( 'lead' );
    $sprint = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8097', 'quests' => array(
      array( 'title' => 'sent', 'size' => 'medium', 'xp_value' => 99999, 'ap_cost' => 9999 ),
      array( 'title' => 'sent without a size', 'xp_value' => 99999 ),
    ) ) )['data'];
    $sid = $sprint['id'];
    $res['created'] = array_map( $worth, $sprint['quests'] );
    $add = function ( $body ) use ( $call, $lead, $sid ) {
      $quests = $call( $lead, 'POST', "/xp/v1/sprints/{$sid}/quests", $body )['data']['sprint']['quests'];
      return end( $quests );
    };
    $boss             = $add( array( 'title' => 'boss', 'size' => 'boss', 'xp_value' => 99999, 'ap_cost' => 9999 ) );
    $res['add_boss']  = $worth( $boss );
    $res['add_plain'] = $worth( $add( array( 'title' => 'plain' ) ) );
    $res['add_bogus'] = $worth( $add( array( 'title' => 'bogus', 'size' => 'galactic' ) ) );

    // A Quest from before sizes, worth more than any size allows, and one worth less.
    $old = $add( array( 'title' => 'old big' ) );
    $wpdb->query( $wpdb->prepare( "UPDATE {$t['quests']} SET xp_value = 5000, ap_cost = 900" . ( isset( $old['size'] ) ? ", size = ''" : '' ) . ' WHERE id = %s', $old['id'] ) );
    $low = $add( array( 'title' => 'old low' ) );
    $wpdb->query( $wpdb->prepare( "UPDATE {$t['quests']} SET xp_value = 40, ap_cost = 5" . ( isset( $low['size'] ) ? ", size = ''" : '' ) . ' WHERE id = %s', $low['id'] ) );
    $mate = $person( 'mate' );
    $call( $lead, 'POST', "/xp/v1/sprints/{$sid}/members", array( 'user_id' => $mate, 'role' => 'member' ) );
    $verify = function ( $id ) use ( $call, $lead, $mate, $sid ) {
      $call( $lead, 'POST', "/xp/v1/sprints/{$sid}/quests/{$id}/submit", array() );
      return $call( $mate, 'POST', "/xp/v1/sprints/{$sid}/quests/{$id}/accept", array() )['status'];
    };
    // What the hook tells listeners (the CRM log) was paid, which the limit can lower.
    $told = array();
    add_action( 'xophz_hog_quest_verified', function ( $q ) use ( &$told ) { $told[] = $q['xp_paid'] ?? null; } );
    $res['verify_status'] = array( $verify( $old['id'] ), $verify( $low['id'] ), $verify( $boss['id'] ), $verify( $boss['id'] ) );
    $res['verify_paid']   = $paid( $lead );
    $res['verify_told']   = $told;

    // Blueprints: saved from a Sprint, and older ones that only know xp_value.
    $saved = $call( $lead, 'POST', "/xp/v1/sprints/{$sid}/save-blueprint", array( 'title' => 'x8097' ) )['data'];
    $res['saved_sizes'] = array_column( $saved['template']['quests'] ?? array(), 'size', 'title' );
    $res['from_saved']  = array_map( $worth, $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8097 b', 'blueprint_id' => $saved['id'] ) )['data']['quests'] );
    $older = $call( $lead, 'POST', '/xp/v1/sprint-blueprints', array( 'title' => 'x8097 old', 'template' => array( 'quests' => array(
      array( 'title' => 'a', 'xp_value' => 99999 ), array( 'title' => 'b', 'xp_value' => 299 ), array( 'title' => 'c', 'xp_value' => 149 ), array( 'title' => 'd' ),
    ) ) ) )['data'];
    $res['from_older'] = array_map( $worth, $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8097 c', 'blueprint_id' => $older['id'] ) )['data']['quests'] );

    // Check-ins.
    $check = function ( $as, $sprint_id, $note ) use ( $call ) {
      return $call( $as, 'POST', "/xp/v1/sprints/{$sprint_id}/checkin", array( 'note' => $note ) )['data']['checkins'];
    };
    $check( $lead, $sid, 'first' );
    $notes = array_column( $check( $lead, $sid, 'second' ), 'xp_awarded', 'note' );
    ksort( $notes );
    $res['checkin_notes'] = $notes;
    $res['checkin_paid']  = $paid( $lead, 'hog_sprint_checkin' );
    $other = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8097 d' ) )['data']['id'];
    $res['checkin_other_sprint'] = array_column( $check( $lead, $other, 'elsewhere' ), 'xp_awarded' );

    if ( $rewards ) {
      $pay = function ( $user, $quest, $size ) use ( $rewards ) {
        $r = $rewards::pay_quest( $user, 'x8097-' . $user . '-' . $quest, $size, 'x8097' );
        return array( $r['paid_xp'], $r['capped'] );
      };
      $worker = $person( 'worker' );
      $res['day']      = array( $pay( $worker, 1, 'small' ), $pay( $worker, 2, 'boss' ), $pay( $worker, 3, 'boss' ), $pay( $worker, 4, 'small' ) );
      $res['day_rows'] = $paid( $worker );
      $twice = $person( 'twice' );
      $res['twice']      = array( $pay( $twice, 1, 'boss' ), $pay( $twice, 1, 'boss' ) );
      $res['twice_rows'] = $paid( $twice );
      $res['sizes_from_xp'] = array_map( array( $rewards, 'size_from_xp' ), array( 0, 149, 150, 299, 300, 99999 ) );

      // The day is the site's, 14 hours ahead of the UTC times in the ledger.
      add_filter( 'pre_option_timezone_string', function () { return 'Pacific/Kiritimati'; } );
      $midnight = strtotime( get_gmt_from_date( current_time( 'Y-m-d' ) . ' 00:00:00' ) . ' UTC' );
      $earned   = function ( $name, $at ) use ( $person ) {
        $id = $person( $name );
        Xophz_Compass_Xp_Ledger::record( array( 'user_id' => $id, 'xp_delta' => 600, 'source_type' => 'hog_sprint_quest', 'source_id' => 'x8097', 'idempotency_key' => 'x8097_' . $id, 'created_at' => gmdate( 'Y-m-d H:i:s', $at ) ) );
        return $id;
      };
      $res['yesterday'] = $pay( $earned( 'yesterday', $midnight - 1 ), 1, 'small' );
      $res['today']     = $pay( $earned( 'today', $midnight ), 1, 'small' );

      $customers_earn = false;
      $free = $person( 'free' ); $pro = $person( 'pro' );
      update_user_meta( $pro, '_xp_is_pro', 'yes' );
      $res['free_member'] = array( $pay( $free, 1, 'boss' ), $paid( $free ) );
      $res['pro_member']  = array( $pay( $pro, 1, 'boss' ), $paid( $pro ) );
      $gp = $rewards::pay( $free, 25, 5, 10, 'hog_test', 'x8097', 'x8097_gp_' . $free, 'x8097' );
      $res['free_gp'] = array( $gp['paid_xp'], (int) $wpdb->get_var( $wpdb->prepare( "SELECT gp_delta FROM {$ledger} WHERE user_id = %d AND source_type = 'hog_test'", $free ) ) );
      $customers_earn = true;
    }

    // The upgrade, on tables of its own so real Quests keep their sizes.
    $real_prefix = $wpdb->prefix;
    $version     = get_option( Xophz_Compass_Xp_Sprints_Schema::OPTION );
    $wpdb->prefix = $real_prefix . 'x8097_';
    try {
      $sql = Xophz_Compass_Xp_Sprints_Schema::tables( $wpdb->prefix, $wpdb->get_charset_collate() )[ $wpdb->prefix . 'hog_quests' ];
      $wpdb->query( preg_replace( '/^\\s*size varchar.*$/m', '', $sql ) );
      $wpdb->insert( $wpdb->prefix . 'hog_quests', array( 'id' => 'keep', 'sprint_id' => 's', 'title' => 'kept', 'xp_value' => 120 ) );
      $columns = function () use ( $wpdb ) { return $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}hog_quests" ); };
      $res['size_before'] = in_array( 'size', $columns(), true );
      foreach ( array( 1, 2 ) as $run ) {
        update_option( Xophz_Compass_Xp_Sprints_Schema::OPTION, '3' );
        ( new Xophz_Compass_Xp_Sprints_Schema() )->maybe_install();
        // A page load may have finished the upgrade first, which leaves this process a stale copy.
        wp_cache_delete( Xophz_Compass_Xp_Sprints_Schema::OPTION, 'options' );
        $res['upgrade'][] = array(
          get_option( Xophz_Compass_Xp_Sprints_Schema::OPTION ),
          count( array_keys( $columns(), 'size', true ) ),
          $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}hog_quests", ARRAY_A )['size'] ?? null,
          (int) $wpdb->get_var( "SELECT xp_value FROM {$wpdb->prefix}hog_quests WHERE id = 'keep'" ),
        );
      }
    } finally {
      foreach ( Xophz_Compass_Xp_Sprints_Schema::table_names( $real_prefix . 'x8097_' ) as $table ) { $wpdb->query( "DROP TABLE IF EXISTS {$table}" ); }
      $wpdb->prefix = $real_prefix;
      update_option( Xophz_Compass_Xp_Sprints_Schema::OPTION, $version );
    }
  } finally {
    $sids = $wpdb->get_col( $wpdb->prepare( "SELECT sprint_id FROM {$t['sprint_members']} WHERE user_id = %d", $people[0] ) );
    $cleanup( $people, $sids );
  }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

const SMALL = ['small', 75, 10];
const MEDIUM = ['medium', 150, 20];
const BOSS = ['boss', 300, 35];

describe('Quest sizes', () => {
  it('decide XP and AP when a Quest is added, whatever numbers are sent', () => {
    assert.deepStrictEqual(out.add_boss, BOSS);
  });
  it('are small when missing or unknown', () => {
    assert.deepStrictEqual(out.add_plain, SMALL);
    assert.deepStrictEqual(out.add_bogus, SMALL);
  });
  it('decide XP and AP for Quests sent with a new Sprint', () => {
    assert.deepStrictEqual(out.created, [MEDIUM, SMALL]);
  });
  it('are worked out from XP at 150 and 300', () => {
    assert.deepStrictEqual(out.sizes_from_xp, ['small', 'small', 'medium', 'medium', 'boss', 'boss']);
  });
  it('are saved into a blueprint and come back from it', () => {
    assert.deepStrictEqual(out.saved_sizes, { sent: 'medium', 'sent without a size': 'small', boss: 'boss', plain: 'small', bogus: 'small', 'old big': 'boss', 'old low': 'small' });
    assert.deepStrictEqual(out.from_saved, [MEDIUM, SMALL, BOSS, SMALL, SMALL, BOSS, SMALL]);
  });
  it('are worked out for blueprints saved before sizes', () => {
    assert.deepStrictEqual(out.from_older, [BOSS, MEDIUM, SMALL, SMALL]);
  });
});

describe('Quest payments', () => {
  it('pay an older Quest its own numbers, up to 300 XP and 35 AP, and stop at the daily limit', () => {
    assert.deepStrictEqual(out.verify_status, [200, 200, 200, 409]);
    assert.deepStrictEqual(out.verify_paid, [[300, 35], [40, 5], [260, 35]]);
  });
  it('tell listeners what was really paid', () => {
    assert.deepStrictEqual(out.verify_told, [300, 40, 260]);
  });
  it('stop at 600 XP in a day, say so, and still pay AP', () => {
    assert.deepStrictEqual(out.day, [[75, false], [300, false], [225, true], [0, true]]);
    assert.deepStrictEqual(out.day_rows, [[75, 10], [300, 35], [225, 35], [0, 10]]);
  });
  it('pay the same Quest once', () => {
    assert.deepStrictEqual(out.twice, [[300, false], [0, false]]);
    assert.deepStrictEqual(out.twice_rows, [[300, 35]]);
  });
  it('count the day in the site time zone', () => {
    assert.deepStrictEqual(out.yesterday, [75, false]);
    assert.deepStrictEqual(out.today, [0, true]);
  });
});

describe('Check-ins', () => {
  it('pay once a day per Sprint and keep every note', () => {
    assert.deepStrictEqual(out.checkin_notes, { first: 10, second: 0 });
    assert.deepStrictEqual(out.checkin_paid, [[10, 0]]);
    assert.deepStrictEqual(out.checkin_other_sprint, [10]);
  });
});

describe('Paid-plan rule', () => {
  it('pays no XP or AP to a free member when customers may not earn', () => {
    assert.deepStrictEqual(out.free_member, [[0, false], []]);
    assert.deepStrictEqual(out.free_gp, [0, 10]);
  });
  it('still pays a pro member', () => {
    assert.deepStrictEqual(out.pro_member, [[300, false], [[300, 35]]]);
  });
});

describe('Sprint schema 3 to 5', () => {
  it('adds the size column once, keeps rows and can run again', () => {
    assert.strictEqual(out.size_before, false);
    assert.deepStrictEqual(out.upgrade, [['5', 1, '', 120], ['5', 1, '', 120]]);
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 4).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
