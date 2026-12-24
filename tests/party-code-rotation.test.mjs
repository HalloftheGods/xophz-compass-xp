/**
 * #8114: a party gets a new invite code when someone is removed, when it goes private, and, for
 * Family and Company parties, once after the update that stopped showing codes to outsiders.
 * Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/party-code-rotation.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}
  $sessions = 'Xophz_Compass_Xp_Party_Sessions';
  $lead = $mk( 'lead' ); $mate = $mk( 'mate' ); $out = $mk( 'out' );
  $pids = array(); $res = array();
  // The one-time run touches every party on the site, so put the real ones back afterwards.
  $before = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", $sessions::META_INVITE_CODE ) );
  try {
    $new = function ( $archetype ) use ( $call, $lead, &$pids ) {
      $d = $call( $lead, 'POST', '/xp/v1/parties', array( 'title' => 'x8114', 'archetype' => $archetype ) )['data'];
      $pids[] = $d['id'];
      return $d;
    };
    $raw  = function ( $archetype, $status, $code ) use ( $lead, $sessions, &$pids ) {
      $id = wp_insert_post( array( 'post_type' => Xophz_Compass_Xp_Parties::CPT, 'post_status' => $status, 'post_author' => $lead, 'post_title' => 'x8114' ) );
      $pids[] = $id;
      update_post_meta( $id, $sessions::META_ARCHETYPE, $archetype );
      if ( $code ) { update_post_meta( $id, $sessions::META_INVITE_CODE, $code ); }
      return $id;
    };
    $code = function ( $id ) use ( $sessions ) { return (string) get_post_meta( $id, $sessions::META_INVITE_CODE, true ); };
    $join = function ( $as, $code ) use ( $call ) { $r = $call( $as, 'POST', '/xp/v1/parties/join-code', array( 'code' => $code ) ); return array( $r['status'], $r['data']['code'] ?? '' ); };

    // Removing someone, over both routes, and leaving by choice.
    foreach ( array( 'gaming' => array( 'POST', '/remove' ), 'family' => array( 'DELETE', '' ) ) as $type => $how ) {
      $p   = $new( $type );
      $pid = $p['id'];
      $c1  = $p['invite_code'];
      $row = array( 'joined' => $join( $mate, $c1 ) );
      $call( $lead, $how[0], "/xp/v1/parties/{$pid}/members/{$out}{$how[1]}" );
      $row['not_a_member'] = $code( $pid ) === $c1;
      $row['leader']       = array( $call( $lead, $how[0], "/xp/v1/parties/{$pid}/members/{$lead}{$how[1]}" )['status'], $code( $pid ) === $c1 );
      $row['refused']      = $call( $out, $how[0], "/xp/v1/parties/{$pid}/members/{$mate}{$how[1]}" )['status'] >= 400 && $code( $pid ) === $c1;
      $r  = $call( $lead, $how[0], "/xp/v1/parties/{$pid}/members/{$mate}{$how[1]}" );
      $c2 = $r['data']['invite_code'];
      $row['removed'] = array( $r['status'], $c2 !== $c1, $c2 === $code( $pid ), 1 === preg_match( '/^HOG-[A-HJ-NP-Z2-9]{6}$/', $c2 ) );
      $row['old_new'] = array( $join( $mate, $c1 ), $join( $mate, $c2 ) );
      $call( $mate, 'POST', "/xp/v1/parties/{$pid}/leave" );
      $row['left']    = $code( $pid ) === $c2;
      $res[ $type ]   = $row;
    }

    // Changing the kind of party.
    $p = $new( 'builder' );
    $res['kinds'] = array();
    foreach ( array( 'gaming', 'family', 'family', 'company', 'builder' ) as $type ) {
      $was = $code( $p['id'] );
      $r   = $call( $lead, 'POST', "/xp/v1/parties/{$p['id']}", array( 'archetype' => $type ) );
      $res['kinds'][] = array( $type, $code( $p['id'] ) !== $was, $r['data']['invite_code'] === $code( $p['id'] ) );
    }

    // The one-time run.
    $res['hooked'] = false;
    foreach ( $GLOBALS['wp_filter']['init']->callbacks as $level ) {
      foreach ( $level as $cb ) { if ( is_array( $cb['function'] ) && 'retire_seen_codes' === $cb['function'][1] ) { $res['hooked'] = true; } }
    }
    $rows = array( 'family' => $raw( 'family', 'publish', 'HOG-OLD001' ), 'company' => $raw( 'company', 'publish', 'HOG-OLD002' ), 'draft' => $raw( 'family', 'draft', 'HOG-OLD003' ), 'gaming' => $raw( 'gaming', 'publish', 'HOG-OLD004' ) );
    for ( $i = 0; $i < 12; $i++ ) { $rows[ "more{$i}" ] = $raw( 'family', 'publish', 'HOG-OLD1' . $i ); }
    $snap = function () use ( $rows, $code ) { return array_map( $code, $rows ); };
    $old  = $snap();
    $ran_already = get_option( 'xophz_xp_party_codes_retired' );
    $parties = new Xophz_Compass_Xp_Parties( 'xp', '1' );
    $parties->retire_seen_codes();
    $res['already_done'] = $ran_already && $snap() === $old;
    delete_option( 'xophz_xp_party_codes_retired' );
    $parties->retire_seen_codes();
    $first = $snap();
    $res['kept']   = array_keys( array_intersect_assoc( $old, $first ) );
    $res['unique'] = count( array_unique( $first ) ) === count( $first );
    $parties->retire_seen_codes();
    $res['second'] = $snap() === $first;
  } finally {
    foreach ( $before as $m ) { update_post_meta( (int) $m->post_id, $sessions::META_INVITE_CODE, $m->meta_value ); }
    $cleanup( array( $lead, $mate, $out ), array(), $pids );
  }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

describe('Party invite code replacement (#8114)', () => {
  for (const type of ['gaming', 'family']) {
    it(`replaces the code of a ${type} party when a member is removed`, () => {
      assert.deepStrictEqual(out[type].joined, [200, '']);
      assert.deepStrictEqual(out[type].removed, [200, true, true, true]);
      assert.deepStrictEqual(out[type].old_new, [[404, 'invite_not_found'], [200, '']]);
    });

    it(`keeps the code of a ${type} party when nobody was removed`, () => {
      assert.strictEqual(out[type].not_a_member, true, 'not a member');
      assert.deepStrictEqual(out[type].leader, [400, true], 'leader');
      assert.strictEqual(out[type].refused, true, 'refused');
      assert.strictEqual(out[type].left, true, 'left by choice');
    });
  }

  it('replaces the code only when a listed party becomes unlisted', () => {
    assert.deepStrictEqual(out.kinds, [
      ['gaming', false, true], ['family', true, true], ['family', false, true], ['company', false, true], ['builder', false, true],
    ]);
  });

  it('replaces every existing Family and Company code once, and no others', () => {
    assert.strictEqual(out.hooked, true, 'runs on init');
    assert.strictEqual(out.already_done, true, 'does nothing once done');
    assert.deepStrictEqual(out.kept, ['gaming']);
    assert.strictEqual(out.unique, true);
    assert.strictEqual(out.second, true);
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 8).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
