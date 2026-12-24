/**
 * #8106: a seat at a Pact is taken once, by one person, through a single-use invite.
 * Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/pact-seats.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, PACT_HELPERS, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}${PACT_HELPERS}
  $lead = $mk( 'lead' ); $ann = $mk( 'ann' ); $bob = $mk( 'bob' ); $res = array(); $sid = '';
  try {
    $three = $terms( array( 'seats' => array( array( 'id' => 's1', 'label' => 'Maker' ), array( 'id' => 's2', 'label' => 'Client' ), array( 'id' => 's3', 'label' => 'Friend' ) ) ) );
    $r = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8106s', 'kit' => 'handshake', 'terms' => $three ) );
    $sid = $r['data']['id']; $code = $r['data']['invite_code'];
    $err    = function ( $r ) { return array( $r['status'], $r['data']['code'] ?? '' ); };
    $invite = function ( $as, $body ) use ( $call, $sid ) { return $call( $as, 'POST', "/xp/v1/sprints/{$sid}/invites", $body ); };
    $redeem = function ( $as, $token ) use ( $call ) { return $call( $as, 'POST', "/xp/v1/invites/{$token}/redeem" ); };
    $seats  = function () use ( $call, $sid, $lead, $ann, $bob ) {
      $who = array( $lead => 'lead', $ann => 'ann', $bob => 'bob', 0 => '' ); $o = array();
      foreach ( $call( $lead, 'GET', "/xp/v1/sprints/{$sid}/terms" )['data']['seats'] as $s ) { $o[ $s['id'] ] = $who[ $s['user_id'] ]; }
      return $o;
    };
    $i2 = $invite( $lead, array( 'role' => 'client_guest', 'seat_id' => 's2', 'max_uses' => 50 ) );
    $i3 = $invite( $lead, array( 'role' => 'member', 'seat_id' => 's3' ) );
    $res['invite'] = array( $i2['data']['seat_id'], $i2['data']['max_uses'], $err( $invite( $lead, array( 'seat_id' => 's1' ) ) ), $err( $invite( $lead, array( 'seat_id' => 's9' ) ) ) );
    $r = $redeem( $ann, $i2['data']['token'] );
    $res['seated'] = array( $r['status'], $r['data']['viewer_role'], $seats() );
    $res['again']  = array( $redeem( $ann, $i2['data']['token'] )['status'], $err( $redeem( $bob, $i2['data']['token'] ) ) );
    $res['two_seats'] = array( $err( $redeem( $ann, $i3['data']['token'] ) ), $seats() );
    $call( $bob, 'POST', "/xp/v1/sprints/summon/{$code}" );
    $res['code'] = $seats();
    $res['member_takes'] = array( $redeem( $bob, $i3['data']['token'] )['status'], $seats() );
    $clear = function ( $as, $seat ) use ( $call, $sid ) { return $call( $as, 'POST', "/xp/v1/sprints/{$sid}/seats/{$seat}/clear" ); };
    $res['clear'] = array( $err( $clear( $ann, 's3' ) ), $clear( $lead, 's3' )['status'], $seats(), $err( $clear( $lead, 's3' ) ), $err( $clear( $lead, 's9' ) ) );
    // Dropping a seat from the draft lets its person go.
    $call( $lead, 'POST', "/xp/v1/sprints/{$sid}/terms", $terms( array( 'seats' => array( array( 'id' => 's1', 'label' => 'Maker' ), array( 'id' => 's4', 'label' => 'Buyer' ) ), 'promises' => array() ) ) );
    $res['dropped'] = $seats();
    $res['events'] = array_reverse( wp_list_pluck( $call( $lead, 'GET', "/xp/v1/sprints/{$sid}/chronicle" )['data']['events'], 'type' ) );
  } finally { $cleanup( array( $lead, $ann, $bob ), array_filter( array( $sid ) ) ); }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

describe('Pact seats', () => {
  it('makes a seat invite single use, for an empty seat only', () => assert.deepEqual(out.invite, ['s2', 1, [409, 'seat_taken'], [404, 'seat_not_found']]));
  it('seats whoever redeems it, once', () => {
    assert.deepEqual(out.seated, [200, 'client_guest', { s1: 'lead', s2: 'ann', s3: '' }]);
    assert.deepEqual(out.again, [200, [410, 'invite_used_up']]);
  });
  it('gives one person one seat', () => assert.deepEqual(out.two_seats, [[409, 'already_seated'], { s1: 'lead', s2: 'ann', s3: '' }]));
  it('never seats anyone from the reusable code', () => assert.deepEqual(out.code, { s1: 'lead', s2: 'ann', s3: '' }));
  it('seats someone already on the roster', () => assert.deepEqual(out.member_takes, [200, { s1: 'lead', s2: 'ann', s3: 'bob' }]));
  it('lets only the lead empty an unsealed seat', () => assert.deepEqual(out.clear, [[403, 'forbidden'], 200, { s1: 'lead', s2: 'ann', s3: '' }, [409, 'seat_empty'], [404, 'seat_not_found']]));
  it('follows the seats in the draft', () => assert.deepEqual(out.dropped, { s1: 'lead', s4: '' }));
  it('records who joined and sat', () => assert.deepEqual(out.events, ['created', 'seated', 'joined', 'seated', 'joined', 'seated', 'seat_cleared', 'seat_cleared']));
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 40).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
