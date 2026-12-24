/**
 * #8107: a seal is one person's agreement to one exact version, and terms take effect when every
 * seat has sealed. Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/pact-seals.test.mjs`, or through run-tests.mjs.
 */

import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, PACT_HELPERS, runWp } from './lib/wp-live.mjs';

/** Shared by each script: a Pact with a lead (Maker, s1) and a client (s2), offered. */
const TABLE = `
  $err  = function ( $r ) { return array( $r['status'], $r['data']['code'] ?? '' ); };
  $post = function ( $as, $sid, $path, $body = array() ) use ( $call ) { return $call( $as, 'POST', "/xp/v1/sprints/{$sid}{$path}", $body ); };
  $get  = function ( $as, $sid, $path = '' ) use ( $call ) { return $call( $as, 'GET', "/xp/v1/sprints/{$sid}{$path}" ); };
  $sit  = function ( $sid, $lead, $user, $seat, $role = 'client_guest' ) use ( $call, $post ) {
    $token = $post( $lead, $sid, '/invites', array( 'role' => $role, 'seat_id' => $seat ) )['data']['token'];
    return $call( $user, 'POST', "/xp/v1/invites/{$token}/redeem" )['status'];
  };
  $table = function ( $lead, $client, $over = array() ) use ( $call, $post, $sit, $terms ) {
    $sid = $call( $lead, 'POST', '/xp/v1/sprints', array( 'kit' => 'handshake', 'terms' => $terms( $over ) ) )['data']['id'];
    $sit( $sid, $lead, $client, 's2' );
    $post( $lead, $sid, '/terms/offer' );
    return $sid;
  };
  $seal = function ( $as, $sid, $over = array() ) use ( $get, $post, $as_lead ) {
    $open = $get( $as_lead ?: $as, $sid, '/terms' )['data']['open'] ?? array( 'version' => 1, 'fingerprint' => '' );
    return $post( $as, $sid, '/seal', $over + array( 'version' => $open['version'], 'fingerprint' => $open['fingerprint'], 'typed_name' => 'Name Typed' ) );
  };
  $types = function ( $as, $sid ) use ( $get ) { return array_reverse( wp_list_pluck( $get( $as, $sid, '/chronicle' )['data']['events'], 'type' ) ); };
`;

const out = runWp(`${PHP_HELPERS}${PACT_HELPERS}
  $lead = $mk( 'lead' ); $client = $mk( 'client' ); $mate = $mk( 'mate' ); $admin = $mk( 'admin' ); $as_lead = $lead; $sids = array(); $res = array();
  ( new WP_User( $admin ) )->set_role( 'administrator' );
  ${TABLE}
  try {
    $money = array( 'money' => array( 'billing_type' => 'fixed', 'budget_cents' => 50000, 'deposit_percent' => 20 ), 'target_date' => '2027-05-06' );
    $sid = $sids[] = $table( $lead, $client, $money );
    $post( $lead, $sid, '/members', array( 'user_id' => $mate, 'role' => 'lead' ) );

    // Who cannot seal, and what does not count.
    $res['refused'] = array(
      'admin'    => $err( $seal( $admin, $sid ) ),
      'unseated' => $err( $seal( $mate, $sid ) ),
      'name'     => $err( $seal( $client, $sid, array( 'typed_name' => '  ' ) ) ),
      'print'    => $err( $seal( $client, $sid, array( 'fingerprint' => str_repeat( 'a', 64 ) ) ) ),
    );
    $r = $seal( $client, $sid, array( 'version' => 9 ) );
    $res['stale'] = array( $err( $r ), $r['data']['data']['current']['version'] ?? null );
    $res['admin'] = array( $get( $admin, $sid )['data']['viewer_role'], $err( $post( $admin, $sid, '', array( 'title' => 'x' ) ) ), $err( $post( $admin, $sid, '/checkin', array( 'note' => 'x' ) ) ), $err( $post( $admin, $sid, '/quests', array( 'title' => 'x' ) ) ), $err( $post( $admin, $sid, '/ledger', array( 'description' => 'x', 'amount_cents' => 1 ) ) ), $get( $admin, $sid, '/terms' )['data']['can'] );

    // The lead edits after offering, so the client's page is out of date.
    $shown = $get( $client, $sid, '/terms' )['data']['open'];
    $post( $lead, $sid, '/terms', $terms( $money + array( 'ending' => 'Changed' ) ) );
    $post( $lead, $sid, '/terms/offer' );
    $r = $post( $client, $sid, '/seal', array( 'version' => $shown['version'], 'fingerprint' => $shown['fingerprint'], 'typed_name' => 'C' ) );
    $res['edited'] = array( $err( $r ), $r['data']['data']['current']['version'] );

    // One seal is not an agreement. Two are.
    $r = $seal( $lead, $sid );
    $d = $get( $lead, $sid )['data'];
    $res['one'] = array( $r['status'], $d['status'], count( $d['quests'] ), array_column( $r['data']['seats'], 'sealed', 'id' ), $r['data']['seats'][0]['typed_name'] );
    $res['clear_sealed'] = $err( $post( $lead, $sid, '/seats/s1/clear' ) );
    $res['twice'] = array( $seal( $lead, $sid )['status'], array_count_values( $types( $lead, $sid ) )['sealed'] );
    $r = $seal( $client, $sid );
    $d = $get( $lead, $sid )['data'];
    $q = $d['quests'][0];
    $res['two'] = array( $r['status'], $r['data']['open'], $r['data']['sealed']['version'], $d['status'], $d['budget_cents'], $d['billing_type'], $d['deposit_percent'], $d['target_date'], $d['title'] );
    $res['quest'] = array( count( $d['quests'] ), $q['title'], $q['promise_id'], $q['size'], $q['assignee_id'] === $lead, $q['accepter_id'] === $client, $q['status'] );
    $res['after'] = array( $seal( $client, $sid, array( 'version' => 2, 'fingerprint' => $r['data']['sealed']['fingerprint'] ) )['status'], $err( $post( $lead, $sid, '', array( 'budget_cents' => 1 ) ) ), $err( $post( $client, $sid, '/sign' ) ) );
    $res['events'] = array_count_values( $types( $lead, $sid ) );
    $res['chain']  = $get( $lead, $sid, '/chronicle/verify' )['data']['ok'];

    // A change waits for everyone; the sealed terms stay in force.
    $p1   = $terms()['promises'][0];
    $next = $terms( $money + array( 'promises' => array( array( 'what' => 'Bake two loaves', 'size' => 'boss' ) + $p1, array( 'id' => 'p2', 'what' => 'Deliver them' ) + $p1 ) ) );
    $res['propose'] = array( $err( $post( $mate, $sid, '/terms', $next ) ), $post( $client, $sid, '/terms', $next )['status'], $err( $post( $lead, $sid, '/terms/offer' ) ) );
    $r = $seal( $client, $sid );
    $d = $get( $lead, $sid )['data'];
    $res['pending'] = array( $d['status'], count( $d['quests'] ), $d['quests'][0]['title'], $r['data']['sealed']['version'], $r['data']['open']['version'], count( $r['data']['changes'] ) );
    $seal( $lead, $sid );
    $d = $get( $lead, $sid )['data'];
    $res['amended'] = array( $d['status'], array_column( $d['quests'], 'title' ), $d['quests'][0]['id'] === $q['id'], $d['quests'][0]['size'], $get( $lead, $sid, '/terms/2' )['data']['state'] );

    // Dropping an unfinished promise withdraws its Quest.
    $post( $client, $sid, '/terms', $terms( $money ) ); $post( $client, $sid, '/terms/offer' ); $seal( $client, $sid ); $seal( $lead, $sid );
    $d = $get( $lead, $sid )['data'];
    $res['dropped'] = array( array_column( $d['quests'], 'status', 'promise_id' ), $d['quests_total'] );

    // Nobody can be written out without agreeing to it.
    $three = array( 'seats' => array( array( 'id' => 's1', 'label' => 'Maker' ), array( 'id' => 's3', 'label' => 'New client' ) ), 'promises' => array( array( 'to' => 's3' ) + $p1 ) );
    $post( $lead, $sid, '/terms', $terms( $money + $three ) );
    $res['pending_seat'] = array_column( $get( $lead, $sid, '/terms' )['data']['seats'], 'is_pending', 'id' );
    $sit( $sid, $lead, $mate, 's3', 'member' );
    $post( $lead, $sid, '/terms/offer' ); $seal( $lead, $sid ); $seal( $mate, $sid );
    $res['not_yet'] = array( $get( $lead, $sid, '/terms' )['data']['sealed']['version'], $err( $post( $mate, $sid, '/terms', $terms( $money ) ) ) );
    $seal( $client, $sid );
    $d = $get( $lead, $sid, '/terms' )['data'];
    $res['handed_over'] = array( $d['sealed']['version'], array_column( $d['seats'], 'user_id', 'id' ) === array( 's1' => $lead, 's3' => $mate ) );

    // Saying no, before and after a first agreement.
    $two = $sids[] = $table( $lead, $client );
    $seal( $lead, $two );
    $r = $post( $client, $two, '/decline', array( 'reason' => 'Too soon' ) );
    $res['declined'] = array( $r['status'], $get( $lead, $two )['data']['status'], $r['data']['open']['version'], $r['data']['open']['state'], $get( $lead, $two, '/terms/1' )['data']['decline_reason'], $err( $post( $mate, $two, '/decline' ) ) );
    $post( $lead, $two, '/terms/offer' ); $seal( $lead, $two ); $seal( $client, $two );
    $post( $lead, $two, '/terms', $terms( array( 'title' => 'New' ) ) ); $post( $lead, $two, '/terms/offer' );
    $r = $post( $client, $two, '/decline' );
    $res['declined_change'] = array( $r['data']['open'], $r['data']['sealed']['version'], $get( $lead, $two )['data']['status'], $get( $lead, $two )['data']['title'] );

    // An empty seat holds everything back.
    $three_seats = $call( $lead, 'POST', '/xp/v1/sprints', array( 'kit' => 'handshake', 'terms' => $terms( array( 'seats' => array( array( 'id' => 's1', 'label' => 'A' ), array( 'id' => 's2', 'label' => 'B' ), array( 'id' => 's3', 'label' => 'C' ) ) ) ) ) )['data']['id'];
    $sids[] = $three_seats;
    $sit( $three_seats, $lead, $client, 's2' ); $post( $lead, $three_seats, '/terms/offer' ); $seal( $lead, $three_seats ); $seal( $client, $three_seats );
    $res['empty_seat'] = $get( $lead, $three_seats )['data']['status'];

    // An API key cannot seal, nor can an application password.
    $res['scopes'] = array();
    foreach ( array( 'seal', 'decline', 'terms/offer', 'terms/withdraw' ) as $path ) { $res['scopes'][] = Xophz_Compass_Xp_Key_Scopes::required_scope( '/xp/v1/sprints/(?P<id>[a-zA-Z0-9_-]+)/' . $path, 'POST' ); }
    $GLOBALS['wp_rest_application_password_uuid'] = 'x';
    $res['app_password'] = $err( $seal( $client, $three_seats ) );
    $GLOBALS['wp_rest_application_password_uuid'] = null;

    // Older Sprints keep the way they worked.
    $old = $sids[] = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8107 old' ) )['data']['id'];
    $res['old'] = array( $get( $admin, $old )['data']['viewer_role'], $err( $post( $lead, $old, '/sign' ) ), $err( $seal( $lead, $old ) ) );

    // The account goes; what it agreed to stays.
    wp_delete_user( $client );
    $s = $get( $lead, $two, '/terms' )['data']['seats'][1];
    $res['deleted_account'] = array( $s['sealed'], $s['typed_name'], $get( $lead, $two, '/chronicle/verify' )['data']['ok'] );
  } finally { $cleanup( array( $lead, $client, $mate, $admin ), $sids ); }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

// The last two seals at the same moment, from two processes.
const race = runWp(`${PHP_HELPERS}${PACT_HELPERS} $lead = $mk( 'lead' ); $client = $mk( 'client' ); $as_lead = $lead; ${TABLE}
  $sid = $table( $lead, $client ); $open = $get( $lead, $sid, '/terms' )['data']['open'];
  echo "\\nJSON:" . wp_json_encode( array( 'lead' => $lead, 'client' => $client, 'sid' => $sid, 'version' => $open['version'], 'fingerprint' => $open['fingerprint'] ) ) . "\\n";`);
const sealAs = (user) => new Promise((resolve) => {
  const code = `wp_set_current_user( ${user} ); $r = new WP_REST_Request( 'POST', '/xp/v1/sprints/${race.sid}/seal' ); $r->set_header( 'content-type', 'application/json' ); $r->set_body( '{"version":${race.version},"fingerprint":"${race.fingerprint}","typed_name":"T"}' ); rest_get_server(); usleep( 1000000 - (int) ( fmod( microtime( true ), 1 ) * 1000000 ) ); echo "S" . rest_do_request( $r )->get_status();`;
  let text = '';
  const run = spawn('docker', ['exec', 'u-wordpress', 'wp', '--allow-root', 'eval', code]);
  run.stdout.on('data', (d) => { text += d; });
  run.on('close', () => resolve(text.match(/S(\d+)/)?.[1]));
});
const raced = await Promise.all([sealAs(race.lead), sealAs(race.client)]);
const after = runWp(`${PHP_HELPERS} $sid = '${race.sid}';
  $e = array_count_values( wp_list_pluck( Xophz_Compass_Xp_Pacts_Chronicle::list( $sid, 0, 50 ), 'type' ) );
  $o = array( $e['sealed'], $e['took_effect'] ?? 0, Xophz_Compass_Xp_Pacts_Chronicle::verify( $sid )['ok'], Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $sid )['status'] );
  $cleanup( array( ${race.lead}, ${race.client} ), array( $sid ) );
  echo "\\nJSON:" . wp_json_encode( $o ) . "\\n";`);

describe('Pact seals', () => {
  it('refuses a seal from anyone but the person in the seat', () => {
    assert.deepEqual(out.refused, { admin: [403, 'forbidden'], unseated: [403, 'forbidden'], name: [400, 'missing_name'], print: [409, 'terms_changed'] });
    assert.deepEqual(out.scopes, ['session', 'session', 'session', 'session']);
    assert.deepEqual(out.app_password, [403, 'key_session_required']);
  });
  it('refuses a seal on words that have changed, and shows the current ones', () => {
    assert.deepEqual(out.stale, [[409, 'terms_changed'], 1]);
    assert.deepEqual(out.edited, [[409, 'terms_changed'], 2]);
  });
  it('lets a site admin read a Pact but not act in it', () => {
    const no = [403, 'forbidden'];
    assert.deepEqual(out.admin, ['observer', no, no, no, no, []]);
  });
  it('is not agreed until every seat has sealed', () => {
    assert.deepEqual(out.one, [200, 'offered', 0, { s1: true, s2: false }, 'Name Typed']);
    assert.deepEqual(out.clear_sealed, [409, 'seat_sealed']);
    assert.deepEqual(out.twice, [200, 1]);
    assert.equal(out.empty_seat, 'offered');
  });
  it('puts the terms into effect with the last seal', () => {
    assert.deepEqual(out.two, [200, null, 2, 'active', 50000, 'fixed', 20, '2027-05-06', 'Bread for books']);
    assert.deepEqual(out.quest, [1, 'Bake a loaf', 'p1', 'medium', true, true, 'open']);
    assert.deepEqual(out.after, [200, [409, 'pact_sealed'], [410, 'sign_replaced']]);
    assert.equal(out.events.sealed, 2);
    assert.equal(out.events.took_effect, 1);
    assert.equal(out.chain, true);
  });
  it('takes effect once when the last two seals arrive together', () => {
    assert.deepEqual(raced, ['200', '200']);
    assert.deepEqual(after, [2, 1, true, 'active']);
  });
  it('keeps the old terms in force until everyone seals the new ones', () => {
    assert.deepEqual(out.propose, [[403, 'forbidden'], 200, [200, '']]);
    assert.deepEqual(out.pending, ['active', 1, 'Bake a loaf', 2, 3, 4]);
    assert.deepEqual(out.amended, ['active', ['Bake two loaves', 'Deliver them'], true, 'boss', 'replaced']);
    assert.deepEqual(out.dropped, [{ p1: 'open', p2: 'withdrawn' }, 1]);
  });
  it('needs the seal of someone being replaced', () => {
    assert.deepEqual(out.pending_seat, { s1: false, s2: false, s3: true });
    assert.deepEqual(out.not_yet, [4, [403, 'forbidden']]);
    assert.deepEqual(out.handed_over, [5, true]);
  });
  it('returns to a draft when declined, or to the terms in force', () => {
    assert.deepEqual(out.declined, [200, 'draft', 2, 'draft', 'Too soon', [404, 'not_found']]);
    assert.deepEqual(out.declined_change, [null, 2, 'active', 'Bread for books']);
  });
  it('leaves older Sprints as they were, without a seal', () => assert.deepEqual(out.old, ['lead', [410, 'sign_replaced'], [409, 'no_terms']]));
  it('keeps a seal when its account is deleted', () => assert.deepEqual(out.deleted_account, [true, 'Name Typed', true]));
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 40).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
