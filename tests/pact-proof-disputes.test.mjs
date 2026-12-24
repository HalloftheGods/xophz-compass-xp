/**
 * #8108: every hand-in is kept, only the person a promise was made to can accept it, and nobody
 * settles their own dispute. Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/pact-proof-disputes.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, PACT_HELPERS, PACT_TABLE, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}${PACT_HELPERS}
  $lead = $mk( 'lead' ); $client = $mk( 'client' ); $mate = $mk( 'mate' ); $as_lead = $lead; $sids = array(); $res = array();
  ${PACT_TABLE}
  $xp = function ( $id ) use ( $wpdb ) { return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(xp_delta) FROM ' . Xophz_Compass_Xp_Ledger::table_name() . " WHERE user_id = %d AND source_type = 'hog_sprint_quest'", $id ) ); };
  try {
    $p1  = $terms()['promises'][0];
    $sid = $sids[] = $agree( $lead, $client, array( 'promises' => array( $p1, array( 'id' => 'p2', 'what' => 'Deliver it' ) + $p1 ) ) );
    $post( $lead, $sid, '/members', array( 'user_id' => $mate, 'role' => 'lead' ) );
    $q = array_column( $get( $lead, $sid )['data']['quests'], 'id', 'promise_id' );
    $do = function ( $as, $pid, $act, $body = array() ) use ( $post, $sid, $q ) { return $post( $as, $sid, "/quests/{$q[ $pid ]}/{$act}", $body ); };
    $can = function ( $as, $pid ) use ( $get, $sid ) { foreach ( $get( $as, $sid )['data']['quests'] as $x ) { if ( $x['promise_id'] === $pid ) { return array_keys( array_filter( $x['can'] ) ); } } };

    // Proof.
    $res['can_open'] = array( $can( $lead, 'p1' ), $can( $client, 'p1' ), $can( $mate, 'p1' ) );
    $res['wrong_submit'] = array( $err( $do( $client, 'p1', 'submit' ) ), $err( $do( $mate, 'p1', 'submit' ) ) );
    $res['submit'] = $do( $lead, 'p1', 'submit', array( 'note' => 'First try', 'vault_asset_url' => 'https://example.com/a' ) )['status'];
    $res['can_sent'] = array( $can( $lead, 'p1' ), $can( $client, 'p1' ), $can( $mate, 'p1' ) );
    $res['wrong_accept'] = array( $err( $do( $mate, 'p1', 'accept' ) ), $err( $do( $mate, 'p1', 'send-back', array( 'reason' => 'x' ) ) ), $err( $do( $lead, 'p1', 'accept' ) ) );
    $do( $client, 'p1', 'send-back', array( 'reason' => 'Burnt' ) );
    $do( $lead, 'p1', 'submit', array( 'note' => 'Second try' ) );

    // A failed payment leaves the acceptance standing, and accepting again pays.
    $wpdb->suppress_errors( true );
    $break = function ( $sql ) { return preg_match( '/^INSERT\\\\s.*' . Xophz_Compass_Xp_Ledger::table_name() . '/s', $sql ) ? 'broken sql' : $sql; };
    add_filter( 'query', $break );
    $r = $do( $client, 'p1', 'accept' );
    remove_filter( 'query', $break ); $wpdb->suppress_errors( false );
    $res['unpaid'] = array( $r['status'], $xp( $lead ), $get( $lead, $sid )['data']['quests'][0]['status'] );
    $res['paid_later'] = array( $do( $client, 'p1', 'accept' )['status'], $xp( $lead ), $err( $do( $client, 'p1', 'accept' ) ), $xp( $lead ) );
    $rec = $get( $client, $sid, '/record' )['data'];
    $res['proofs'] = array_map( function ( $x ) { return array( $x['note'], $x['url'], $x['result'], $x['reason'] ); }, $rec['proofs'] );
    $res['locked'] = $err( $post( $lead, $sid, '/terms', $terms( array( 'promises' => array( array( 'what' => 'Bake a bun' ) + $p1 ) ) ) ) );

    $res['others_can_change'] = $post( $lead, $sid, '/terms', $terms( array( 'title' => 'Changed', 'promises' => array( $p1, array( 'id' => 'p2', 'what' => 'Deliver it warm' ) + $p1 ) ) ) )['status'];
    $post( $lead, $sid, '/terms/withdraw' );

    // Disputes, with two seats.
    $open = function ( $as, $body ) use ( $post, $sid ) { return $post( $as, $sid, '/disputes', $body ); };
    $act  = function ( $as, $id, $what, $body = array() ) use ( $post, $sid ) { return $post( $as, $sid, "/disputes/{$id}/{$what}", $body ); };
    $res['open_bad'] = array( $err( $open( $mate, array( 'subject_type' => 'pact', 'reason' => 'x' ) ) ), $err( $open( $client, array( 'subject_type' => 'pact', 'reason' => ' ' ) ) ), $err( $open( $client, array( 'subject_type' => 'promise', 'subject_id' => 'nope', 'reason' => 'x' ) ) ), $err( $open( $client, array( 'subject_type' => 'weather', 'reason' => 'x' ) ) ) );
    $r = $open( $client, array( 'subject_type' => 'promise', 'subject_id' => $q['p2'], 'reason' => 'It never came' ) );
    $d = $r['data']['disputes'][0];
    $res['opened'] = array( $r['status'], $d['state'], $d['reason'], $d['can'], $get( $lead, $sid, '/record' )['data']['disputes'][0]['can'] );
    $res['no_text'] = $err( $act( $lead, $d['id'], 'propose', array( 'resolution' => '' ) ) );
    $r1 = $act( $lead, $d['id'], 'propose', array( 'resolution' => 'Deliver on Friday' ) )['data']['disputes'][0];
    $res['own'] = $err( $act( $lead, $d['id'], 'accept', array( 'resolution_hash' => $r1['resolution_hash'] ) ) );
    $act( $lead, $d['id'], 'propose', array( 'resolution' => 'Deliver on Monday' ) );
    $res['stale'] = $err( $act( $client, $d['id'], 'accept', array( 'resolution_hash' => $r1['resolution_hash'] ) ) );
    $now = $get( $client, $sid, '/record' )['data']['disputes'][0];
    $r = $act( $client, $d['id'], 'accept', array( 'resolution_hash' => $now['resolution_hash'] ) );
    $res['settled'] = array( $r['status'], $r['data']['disputes'][0]['state'], $r['data']['disputes'][0]['resolution'], $err( $act( $client, $d['id'], 'accept', array( 'resolution_hash' => $now['resolution_hash'] ) ) ) );
    $d2 = $open( $lead, array( 'subject_type' => 'pact', 'reason' => 'Late' ) )['data']['disputes'][0]['id'];
    $res['withdraw'] = array( $err( $act( $client, $d2, 'withdraw' ) ), $act( $lead, $d2, 'withdraw' )['data']['disputes'][0]['state'] );

    // With three seats, the person who raised it has to be part of settling it.
    $seats = array( array( 'id' => 's1', 'label' => 'A' ), array( 'id' => 's2', 'label' => 'B' ), array( 'id' => 's3', 'label' => 'C' ) );
    $sid = $sids[] = $call( $lead, 'POST', '/xp/v1/sprints', array( 'kit' => 'handshake', 'terms' => $terms( array( 'seats' => $seats ) ) ) )['data']['id'];
    $sit( $sid, $lead, $client, 's2' ); $sit( $sid, $lead, $mate, 's3', 'member' );
    $post( $lead, $sid, '/terms/offer' );
    foreach ( array( $lead, $client, $mate ) as $who ) { $seal( $who, $sid ); }
    $id = $post( $mate, $sid, '/disputes', array( 'subject_type' => 'pact', 'reason' => 'Unfair' ) )['data']['disputes'][0]['id'];
    $h  = $post( $lead, $sid, "/disputes/{$id}/propose", array( 'resolution' => 'All fine' ) )['data']['disputes'][0]['resolution_hash'];
    $res['three'] = array( $err( $post( $client, $sid, "/disputes/{$id}/accept", array( 'resolution_hash' => $h ) ) ), $post( $mate, $sid, "/disputes/{$id}/accept", array( 'resolution_hash' => $h ) )['data']['disputes'][0]['state'] );
    $res['chain'] = array( $get( $lead, $sids[0], '/chronicle/verify' )['data']['ok'], $get( $lead, $sid, '/chronicle/verify' )['data']['ok'] );
    $res['events'] = $types( $lead, $sids[0] );
  } finally { $cleanup( array( $lead, $client, $mate ), $sids ); }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

const no = [403, 'forbidden'];

describe('Pact proof', () => {
  it('lets the promiser hand in and only the person promised accept', () => {
    assert.deepEqual(out.can_open, [['submit'], [], []]);
    assert.deepEqual(out.wrong_submit, [no, no]);
    assert.equal(out.submit, 200);
    assert.deepEqual(out.can_sent, [[], ['accept', 'send_back'], []]);
    assert.deepEqual(out.wrong_accept, [no, no, [403, 'own_quest']]);
  });
  it('keeps every hand-in with what was decided', () => assert.deepEqual(out.proofs, [['Second try', '', 'accepted', ''], ['First try', 'https://example.com/a', 'sent_back', 'Burnt']]));
  it('stands when payment fails, and pays on a retry, once', () => {
    assert.deepEqual(out.unpaid, [200, 0, 'verified']);
    assert.deepEqual(out.paid_later, [200, 150, [409, 'not_submitted'], 150]);
  });
  it('never changes an accepted promise, but leaves the rest open to change', () => {
    assert.deepEqual(out.locked, [409, 'promise_accepted']);
    assert.equal(out.others_can_change, 200);
  });
});

describe('Pact disputes', () => {
  it('takes a reason and a real subject, from someone at the table', () => {
    assert.deepEqual(out.open_bad, [no, [400, 'missing_reason'], [404, 'subject_not_found'], [400, 'invalid_subject']]);
    assert.deepEqual(out.opened, [200, 'open', 'It never came', ['propose', 'withdraw'], ['propose']]);
  });
  it('is settled by someone other than whoever wrote the resolution, on the words they read', () => {
    assert.deepEqual(out.no_text, [400, 'missing_resolution']);
    assert.deepEqual(out.own, [403, 'own_resolution']);
    assert.deepEqual(out.stale, [409, 'resolution_changed']);
    assert.deepEqual(out.settled, [200, 'resolved', 'Deliver on Monday', [409, 'dispute_settled']]);
  });
  it('is taken back only by whoever raised it', () => assert.deepEqual(out.withdraw, [no, 'withdrawn']));
  it('cannot be settled around whoever raised it', () => assert.deepEqual(out.three, [no, 'resolved']));
  it('is all in an unbroken Chronicle', () => {
    assert.deepEqual(out.chain, [true, true]);
    assert.deepEqual(out.events.slice(-11), ['submitted', 'sent_back', 'submitted', 'accepted', 'withdrawn', 'dispute_opened', 'resolution_proposed', 'resolution_proposed', 'dispute_resolved', 'dispute_opened', 'dispute_withdrawn']);
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 40).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
