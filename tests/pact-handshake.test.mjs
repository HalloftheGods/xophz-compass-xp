/**
 * #8111: two people make a Handshake, keep it and close it, using only the REST routes the app uses.
 * Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/pact-handshake.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, PACT_HELPERS, PACT_TABLE, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}${PACT_HELPERS}
  $ann = $mk( 'ann' ); $bo = $mk( 'bo' ); $as_lead = $ann; $sids = array(); $res = array();
  ${PACT_TABLE}
  $status = function () use ( $get, $ann, &$sid ) { return $get( $ann, $sid )['data']['pact']['status']; };
  try {
    $r   = $call( $ann, 'POST', '/xp/v1/sprints', array( 'kit' => 'handshake', 'title' => 'Bread for books' ) );
    $sid = $sids[] = $r['data']['id'];
    $res['made']  = array( $r['status'], $status() );
    $res['saved'] = $post( $ann, $sid, '/terms', $terms() )['status'];

    $invite = $post( $ann, $sid, '/invites', array( 'role' => 'client_guest', 'seat_id' => 's2' ) )['data'];
    $res['stranger'] = $get( $bo, $sid, '/terms' )['status'];
    $r = $call( $bo, 'POST', "/xp/v1/invites/{$invite['token']}/redeem" );
    $res['joined']  = array( $r['status'], $r['data']['viewer_role'], $get( $bo, $sid, '/terms' )['data']['seats'][1]['user_id'] === $bo );
    $res['offered'] = array( $post( $ann, $sid, '/terms/offer' )['status'], $status() );

    foreach ( array( 'first' => $ann, 'second' => $bo ) as $name => $who ) {
      $res[ $name ] = array( $seal( $who, $sid )['status'], $status() );
    }

    $q = $get( $bo, $sid )['data']['quests'][0];
    $res['promise']  = array( $q['title'], $q['assignee_id'] === $ann, $q['accepter_id'] === $bo );
    $res['handed']   = $post( $ann, $sid, "/quests/{$q['id']}/submit", array( 'note' => 'Baked' ) )['status'];
    $res['accepted'] = array( $post( $bo, $sid, "/quests/{$q['id']}/accept" )['status'], $status() );
    $res['closed']   = array( $post( $ann, $sid, '/close' )['status'], $status() );
    $res['events']   = $types( $bo, $sid );
    $res['whole']    = $get( $bo, $sid, '/chronicle/verify' )['data'];
  } finally { $cleanup( array( $ann, $bo ), $sids ); }
  $res['left'] = array( get_userdata( $ann ), get_userdata( $bo ) );
  foreach ( array_merge( Xophz_Compass_Xp_Pacts_Schema::table_names(), array( $t['sprint_members'], $t['sprint_invites'], $t['quests'] ) ) as $table ) {
    $res['left'][] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE sprint_id = %s", $sids[0] ) );
  }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

describe('A Handshake from start to finish', () => {
  it('is drafted, and joined by invitation only', () => {
    assert.deepEqual(out.made, [200, 'draft']);
    assert.equal(out.saved, 200);
    assert.equal(out.stranger, 404);
    assert.deepEqual(out.joined, [200, 'client_guest', true]);
  });
  it('is in force once both have sealed', () => {
    assert.deepEqual(out.offered, [200, 'offered']);
    assert.deepEqual(out.first, [200, 'offered']);
    assert.deepEqual(out.second, [200, 'active']);
    assert.deepEqual(out.promise, ['Bake a loaf', true, true]);
  });
  it('is proven when the promise is accepted, then closed', () => {
    assert.equal(out.handed, 200);
    assert.deepEqual(out.accepted, [200, 'proven']);
    assert.deepEqual(out.closed, [200, 'closed']);
  });
  it('leaves the whole story in the Chronicle', () => {
    assert.deepEqual(out.events, ['created', 'seated', 'joined', 'seated', 'offered', 'sealed', 'sealed', 'took_effect', 'submitted', 'accepted', 'proven', 'closed']);
    assert.deepEqual(out.whole, { ok: true, broken_at: null, count: 12 });
  });
  it('leaves nothing behind after the test', () => assert.deepEqual(out.left.filter(Boolean), []));
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 40).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
