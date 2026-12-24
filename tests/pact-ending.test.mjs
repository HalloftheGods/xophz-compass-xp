/**
 * #8108: how a Pact finishes, how money mistakes are put right, and that anyone can leave.
 * Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/pact-ending.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, PACT_HELPERS, PACT_TABLE, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}${PACT_HELPERS}
  $lead = $mk( 'lead' ); $client = $mk( 'client' ); $mate = $mk( 'mate' ); $as_lead = $lead; $sids = array(); $res = array();
  ${PACT_TABLE}
  $entry  = function ( $as, $sid, $desc ) use ( $get ) { foreach ( $get( $as, $sid )['data']['ledger'] as $e ) { if ( $e['description'] === $desc ) { return $e; } } return array(); };
  $status = function ( $sid ) use ( $get, $lead ) { return $get( $lead, $sid )['data']['status']; };
  try {
    $sid = $sids[] = $agree( $lead, $client, array( 'money' => array( 'billing_type' => 'fixed', 'budget_cents' => 10000, 'deposit_percent' => 0 ) ) );
    $post( $lead, $sid, '/members', array( 'user_id' => $mate, 'role' => 'lead' ) );
    $qid = $get( $lead, $sid )['data']['quests'][0]['id'];

    // Money: confirmed by another seat, corrected by a reversal.
    $add = function ( $as, $cents, $desc, $type = 'client_payment' ) use ( $post, $sid ) { return $post( $as, $sid, '/ledger', array( 'entry_type' => $type, 'amount_cents' => $cents, 'description' => $desc ) ); };
    $add( $client, 5000, 'paid' );
    $paid = $entry( $lead, $sid, 'paid' )['id'];
    $res['unseated_confirm'] = $err( $post( $mate, $sid, "/ledger/{$paid}/confirm" ) );
    $post( $lead, $sid, "/ledger/{$paid}/confirm" );
    $r = $post( $client, $sid, "/ledger/{$paid}/reverse" );
    $rev = array_values( array_filter( $r['data']['ledger'], function ( $e ) use ( $paid ) { return $e['reverses_id'] === $paid; } ) )[0];
    $res['reversal'] = array( $r['status'], $rev['amount_cents'], $rev['confirmation'], $r['data']['ledger_summary']['gross_revenue_cents'], $err( $post( $lead, $sid, "/ledger/{$paid}/reverse" ) ), $err( $post( $lead, $sid, "/ledger/{$rev['id']}/reverse" ) ), $post( $lead, $sid, "/ledger/{$rev['id']}/confirm" )['data']['ledger_summary']['gross_revenue_cents'] );
    // One still waiting: confirming its reversal settles both.
    $add( $client, 700, 'typo' );
    $typo = $entry( $client, $sid, 'typo' )['id'];
    $rev = array_column( $post( $client, $sid, "/ledger/{$typo}/reverse" )['data']['ledger'], 'id', 'reverses_id' )[ $typo ];
    $r = $post( $lead, $sid, "/ledger/{$rev}/confirm" );
    $res['typo'] = array( $r['data']['ledger_summary']['unconfirmed_cents'], $r['data']['ledger_summary']['gross_revenue_cents'] );

    // Closing.
    $res['close_early'] = $err( $post( $lead, $sid, '/close' ) );
    $post( $lead, $sid, "/quests/{$qid}/submit" ); $post( $client, $sid, "/quests/{$qid}/accept" );
    $res['proven'] = array( $status( $sid ), array_count_values( $types( $lead, $sid ) )['proven'] );
    $add( $client, 100, 'late' );
    $res['close_awaiting'] = $err( $post( $lead, $sid, '/close' ) );
    $post( $lead, $sid, '/ledger/' . $entry( $lead, $sid, 'late' )['id'] . '/confirm' );
    $d = $post( $client, $sid, '/disputes', array( 'subject_type' => 'pact', 'reason' => 'Hm' ) )['data']['disputes'][0]['id'];
    $res['close_disputed'] = array( $err( $post( $lead, $sid, '/close' ) ), $err( $post( $client, $sid, '/close' ) ) );
    $post( $client, $sid, "/disputes/{$d}/withdraw" );
    $post( $client, $sid, '/terms', $terms( array( 'title' => 'Late idea', 'money' => array( 'billing_type' => 'fixed', 'budget_cents' => 1, 'deposit_percent' => 0 ) ) ) );
    $res['closed'] = array( $post( $lead, $sid, '/close' )['status'], $status( $sid ), $get( $lead, $sid, '/terms' )['data']['open'] );

    // Finished means finished.
    $fin = array();
    foreach ( array(
      '' => array( 'title' => 'x' ), '/members' => array( 'user_id' => $mate ), '/checkin' => array( 'note' => 'x' ), '/invites' => array(), '/quests' => array( 'title' => 'x' ),
      "/quests/{$qid}/submit" => array(), '/ledger' => array( 'description' => 'x', 'amount_cents' => 1 ), "/ledger/{$paid}/reverse" => array(), "/ledger/{$paid}/confirm" => array(),
      '/terms' => $terms(), '/terms/offer' => array(), '/seal' => array( 'version' => 1, 'fingerprint' => 'x', 'typed_name' => 'x' ), '/decline' => array(), '/disputes' => array( 'subject_type' => 'pact', 'reason' => 'x' ),
      '/outcome' => array(), '/close' => array(), '/end' => array( 'reason' => 'x' ), '/seats/s1/clear' => array(),
    ) as $path => $body ) { $fin[] = $err( $post( $lead, $sid, $path, $body ) ); }
    $res['finished'] = array_values( array_unique( $fin, SORT_REGULAR ) );
    $last = $get( $lead, $sid )['data'];
    $res['no_buttons'] = array( array_filter( $last['quests'][0]['can'] ), array_filter( array_column( $last['ledger'], 'can_confirm' ) ), array_filter( array_column( $last['ledger'], 'can_reverse' ) ) );
    $res['archived'] = $post( $lead, $sid, '', array( 'status' => 'archived' ) )['data']['status'];

    // Leaving. Nobody else has to agree.
    $two = $sids[] = $agree( $lead, $client );
    $post( $lead, $two, '/members', array( 'user_id' => $mate, 'role' => 'member' ) );
    $res['end_refused'] = array( $err( $post( $mate, $two, '/end', array( 'reason' => 'x' ) ) ), $err( $post( $client, $two, '/end' ) ) );
    $post( $client, $two, '/end', array( 'reason' => 'Moving away' ) );
    $e = $get( $lead, $two, '/chronicle' )['data']['events'][0];
    $res['ended'] = array( $status( $two ), $e['type'], $e['actor_id'] === $client, $e['payload'] );

    // Dropping a draft nobody sealed.
    $draft = $sids[] = $call( $lead, 'POST', '/xp/v1/sprints', array( 'kit' => 'handshake', 'title' => 'x' ) )['data']['id'];
    $res['draft_dropped'] = array( $post( $lead, $draft, '/end' )['status'], $status( $draft ) );

    // No promises: everyone confirms how it turned out.
    $plain = $sids[] = $agree( $lead, $client, array( 'promises' => array() ) );
    $post( $lead, $plain, '/members', array( 'user_id' => $mate, 'role' => 'lead' ) );
    $res['outcome'] = array( $err( $post( $mate, $plain, '/outcome' ) ), $post( $lead, $plain, '/outcome' )['status'], $status( $plain ), $err( $post( $lead, $plain, '/outcome' ) ), $post( $client, $plain, '/outcome' )['status'], $status( $plain ), $err( $post( $lead, $two, '/outcome' ) ) );
    $res['chain'] = array_map( function ( $id ) use ( $get, $lead ) { return $get( $lead, $id, '/chronicle/verify' )['data']['ok']; }, $sids );
    $res['scopes'] = array();
    foreach ( array( 'close', 'end', 'outcome', 'disputes', 'disputes/(?P<did>[a-zA-Z0-9_-]+)/accept' ) as $path ) { $res['scopes'][] = Xophz_Compass_Xp_Key_Scopes::required_scope( '/xp/v1/sprints/(?P<id>[a-zA-Z0-9_-]+)/' . $path, 'POST' ); }
  } finally { $cleanup( array( $lead, $client, $mate ), $sids ); }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

const no = [403, 'forbidden'];

describe('Pact money', () => {
  it('needs confirming by another seat', () => assert.deepEqual(out.unseated_confirm, no));
  it('is corrected by a reversal the other side confirms, once', () => assert.deepEqual(out.reversal, [200, -5000, 'awaiting', 5000, [409, 'already_reversed'], [409, 'is_reversal'], 0]));
  it('settles a waiting mistake together with its reversal', () => assert.deepEqual(out.typo, [0, 0]));
});

describe('Pact endings', () => {
  it('is proven once, when the last promise is accepted', () => assert.deepEqual(out.proven, ['proven', 1]));
  it('closes only when nothing is left open', () => {
    assert.deepEqual(out.close_early, [409, 'not_proven']);
    assert.deepEqual(out.close_awaiting, [409, 'entries_awaiting']);
    assert.deepEqual(out.close_disputed, [[409, 'dispute_open'], no]);
    assert.deepEqual(out.closed, [200, 'closed', null]);
  });
  it('is read-only afterwards, but can be put away', () => {
    assert.deepEqual(out.finished, [[409, 'pact_finished']]);
    assert.deepEqual(out.no_buttons, [[], [], []]);
    assert.equal(out.archived, 'archived');
  });
  it('lets anyone at the table leave, on the record', () => {
    assert.deepEqual(out.end_refused, [no, [400, 'missing_reason']]);
    assert.deepEqual(out.ended, ['ended', 'ended', true, { unfinished: ['p1'], version: 1 }]);
    assert.deepEqual(out.draft_dropped, [200, 'ended']);
  });
  it('without promises, is proven when every seat confirms the outcome', () => assert.deepEqual(out.outcome, [no, 200, 'active', [409, 'already_confirmed'], 200, 'proven', [409, 'pact_finished']]));
  it('keeps every chain whole', () => assert.deepEqual(out.chain, [true, true, true, true]));
  it('is only for people signed in themselves', () => assert.deepEqual(out.scopes, ['session', 'session', 'session', 'session', 'session']));
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 40).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
