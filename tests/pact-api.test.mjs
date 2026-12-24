/**
 * #8109: what the app reads about a Pact, what waits on each person, and erasing personal data.
 * Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/pact-api.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, PACT_HELPERS, PACT_TABLE, runWp } from './lib/wp-live.mjs';

// Every action, by everyone, in every state: the buttons shown must be the ones that work.
const can = runWp(`${PHP_HELPERS}${PACT_HELPERS}
  $lead = $mk( 'lead' ); $client = $mk( 'client' ); $member = $mk( 'member' ); $boss = $mk( 'boss' ); $admin = $mk( 'admin' ); $as_lead = $lead; $sids = array(); $wrong = array(); $seen = array(); $n = 0;
  ( new WP_User( $admin ) )->set_role( 'administrator' );
  ${PACT_TABLE}
  $three = array( 'seats' => array( array( 'id' => 's1', 'label' => 'A' ), array( 'id' => 's2', 'label' => 'B' ), array( 'id' => 's3', 'label' => 'C' ) ) );
  $accept_all = function ( $sid ) use ( $get, $post, $lead, $client ) { $q = $get( $lead, $sid )['data']['quests'][0]['id']; $post( $lead, $sid, "/quests/{$q}/submit" ); $post( $client, $sid, "/quests/{$q}/accept" ); };
  $make = array(
    'old'      => function () use ( $call, $lead ) { return $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8109' ) )['data']['id']; },
    'draft'    => function () use ( $call, $lead, $client, $terms, $three, $sit ) { $s = $call( $lead, 'POST', '/xp/v1/sprints', array( 'kit' => 'handshake', 'terms' => $terms( $three ) ) )['data']['id']; $sit( $s, $lead, $client, 's2' ); return $s; },
    'offered'  => function () use ( $table, $lead, $client ) { return $table( $lead, $client ); },
    'waiting'  => function () use ( $table, $lead, $client, $seal ) { $s = $table( $lead, $client ); $seal( $lead, $s ); return $s; },
    'active'   => function () use ( $agree, $lead, $client ) { return $agree( $lead, $client ); },
    'outcome'  => function () use ( $agree, $lead, $client ) { return $agree( $lead, $client, array( 'promises' => array() ) ); },
    'drafting' => function () use ( $agree, $lead, $client, $post, $terms ) { $s = $agree( $lead, $client ); $post( $client, $s, '/terms', $terms( array( 'title' => 'N' ) ) ); return $s; },
    'amending' => function () use ( $agree, $lead, $client, $post, $terms ) { $s = $agree( $lead, $client ); $post( $client, $s, '/terms', $terms( array( 'title' => 'N' ) ) ); $post( $client, $s, '/terms/offer' ); return $s; },
    'proven'   => function () use ( $agree, $lead, $client, $accept_all ) { $s = $agree( $lead, $client ); $accept_all( $s ); return $s; },
    'disputed' => function () use ( $agree, $lead, $client, $accept_all, $post ) { $s = $agree( $lead, $client ); $accept_all( $s ); $post( $client, $s, '/disputes', array( 'subject_type' => 'pact', 'reason' => 'x' ) ); return $s; },
    'ended'    => function () use ( $agree, $lead, $client, $post, $member, $boss ) { $s = $agree( $lead, $client ); foreach ( array( $member => 'member', $boss => 'lead' ) as $who => $role ) { $post( $lead, $s, '/members', array( 'user_id' => $who, 'role' => $role ) ); } $post( $lead, $s, '/end', array( 'reason' => 'x' ) ); return $s; },
  );
  $try = array(
    'edit_terms'      => function ( $as, $s ) use ( $post, $terms, $three, $get, $lead ) { $row = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $s ); return (int) $row['sealed_version'] ? array( 'status' => 409 ) : $post( $as, $s, '/terms', $terms( count( $get( $lead, $s, '/terms' )['data']['seats'] ) > 2 ? $three : array() ) ); },
    'propose_change'  => function ( $as, $s ) use ( $post, $terms ) { $row = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $s ); return (int) $row['sealed_version'] ? $post( $as, $s, '/terms', $terms( array( 'title' => 'Changed' ) ) ) : array( 'status' => 409 ); },
    'offer'           => function ( $as, $s ) use ( $post ) { return $post( $as, $s, '/terms/offer' ); },
    'withdraw'        => function ( $as, $s ) use ( $post ) { return $post( $as, $s, '/terms/withdraw' ); },
    'seal'            => function ( $as, $s ) use ( $seal, $get ) { $me = array_filter( $get( $as, $s, '/terms' )['data']['seats'], function ( $x ) use ( $as ) { return $x['user_id'] === $as && $x['sealed']; } ); return $me ? array( 'status' => 409 ) : $seal( $as, $s ); },
    'decline'         => function ( $as, $s ) use ( $post ) { return $post( $as, $s, '/decline' ); },
    'invite_seat'     => function ( $as, $s ) use ( $post, $get, $lead ) { $free = array_values( array_filter( $get( $lead, $s, '/terms' )['data']['seats'], function ( $x ) { return ! $x['user_id']; } ) ); return $post( $as, $s, '/invites', array( 'seat_id' => $free[0]['id'] ?? 's2' ) ); },
    'dispute'         => function ( $as, $s ) use ( $post ) { return $post( $as, $s, '/disputes', array( 'subject_type' => 'pact', 'reason' => 'x' ) ); },
    'confirm_outcome' => function ( $as, $s ) use ( $post ) { return $post( $as, $s, '/outcome' ); },
    'close'           => function ( $as, $s ) use ( $post ) { return $post( $as, $s, '/close' ); },
    'end'             => function ( $as, $s ) use ( $post ) { return $post( $as, $s, '/end', array( 'reason' => 'x' ) ); },
    'write_it_up'     => function ( $as, $s ) use ( $post ) { return $post( $as, $s, '/write-up' ); },
  );
  try {
    foreach ( $make as $name => $build ) {
      $new = function () use ( $build, $post, $lead, $member, $boss, $name, $client, &$sids ) {
        $s = $sids[] = $build();
        foreach ( array( $member => 'member', $boss => 'lead' ) + ( 'old' === $name ? array( $client => 'client_guest' ) : array() ) as $who => $role ) { $post( $lead, $s, '/members', array( 'user_id' => $who, 'role' => $role ) ); }
        return $s;
      };
      $s = $new();
      foreach ( array( 'lead' => $lead, 'client' => $client, 'member' => $member, 'boss' => $boss, 'admin' => $admin ) as $role => $as ) {
        $shown = $get( $as, $s )['data']['pact']['can'];
        $seen[ $name ][ $role ] = $shown;
        foreach ( $try as $action => $do ) {
          $status = $do( $as, $s )['status']; $n++;
          $worked = $status < 300;
          if ( $worked !== in_array( $action, $shown, true ) ) { $wrong[] = array( $name, $role, $action, $status ); }
          if ( $worked ) { $s = $new(); }
        }
      }
    }
  } finally { $cleanup( array( $lead, $client, $member, $boss, $admin ), $sids ); }
  echo "\\nJSON:" . wp_json_encode( array( 'wrong' => $wrong, 'n' => $n, 'seen' => $seen ) ) . "\\n";`);

const out = runWp(`${PHP_HELPERS}${PACT_HELPERS}
  $lead = $mk( 'lead' ); $client = $mk( 'client' ); $mate = $mk( 'mate' ); $out = $mk( 'out' ); $as_lead = $lead; $sids = array(); $res = array();
  ${PACT_TABLE}
  $needs = function ( $as ) use ( $call ) { return $call( $as, 'GET', '/xp/v1/pacts/needs-me' )['data']; };
  $count = function ( $n ) { return array( count( $n['seals'] ), count( $n['proofs'] ), count( $n['payments'] ), count( $n['disputes'] ), $n['total'] ); };
  $cost  = function ( $work ) use ( $wpdb ) { wp_set_current_user( 0 ); wp_cache_flush(); $from = $wpdb->num_queries; $work(); return $wpdb->num_queries - $from; };
  try {
    // The pact object.
    $sid = $sids[] = $table( $lead, $client );
    $p = $get( $client, $sid )['data']['pact'];
    $res['object'] = array( $p['status'], $p['kit'], $p['sealed_version'], $p['open_version'], array_column( $p['seats'], 'sealed', 'id' ), $p['flags'] );
    $draft = $sids[] = $call( $lead, 'POST', '/xp/v1/sprints', array( 'kit' => 'handshake', 'title' => 'x' ) )['data']['id'];
    $post( $lead, $draft, '/members', array( 'user_id' => $mate, 'role' => 'member' ) );
    $res['hidden_draft'] = array( $get( $lead, $draft )['data']['pact']['open_version'], $get( $mate, $draft )['data']['pact']['open_version'] );

    // What waits on each person.
    $n = $needs( $client );
    $res['seal'] = array( $count( $n ), $count( $needs( $lead ) ), $n['seals'][0]['sprint_id'] === $sid, $n['seals'][0]['version'], $n['seals'][0]['terms']['promises'][0]['what'], strlen( $n['seals'][0]['fingerprint'] ) );
    $seal( $lead, $sid ); $seal( $client, $sid );
    $q = $get( $lead, $sid )['data']['quests'][0]['id'];
    $post( $lead, $sid, "/quests/{$q}/submit", array( 'note' => 'Here' ) );
    $post( $lead, $sid, '/ledger', array( 'description' => 'Flour', 'amount_cents' => 300 ) );
    $post( $lead, $sid, '/disputes', array( 'subject_type' => 'pact', 'reason' => 'Hm' ) );
    $post( $lead, $sid, '/members', array( 'user_id' => $mate, 'role' => 'lead' ) );
    $n = $needs( $client );
    $res['waiting'] = array( $count( $n ), $count( $needs( $lead ) ), $count( $needs( $mate ) ), $count( $needs( $out ) ), $n['proofs'][0]['note'], $n['payments'][0]['amount_cents'], $n['disputes'][0]['reason'] );
    $post( $lead, $sid, '/end', array( 'reason' => 'x' ) );
    $res['after_end'] = $count( $needs( $client ) );
    $res['end_shown'] = array( $get( $client, $sid )['data']['pact']['ended_reason'], $get( $client, $sid )['data']['pact']['ended_by'] === $lead );

    // Older Sprints: never a made-up seal.
    $old = $sids[] = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8109 old' ) )['data']['id'];
    $wpdb->update( $t['sprints'], array( 'client_signed_at' => '2026-01-02 03:04:05', 'status' => 'cleared' ), array( 'id' => $old ) );
    $p = $get( $lead, $old )['data']['pact'];
    $res['old'] = array( $p['status'], $p['kit'], $p['sealed_version'], $p['seats'], $p['old_sign_off'] );

    // Twenty Pacts cost no more queries than two.
    $two = $sids[] = $agree( $lead, $client );
    $three = $sids[] = $table( $lead, $client );
    $few = array( $cost( function () use ( $call, $lead ) { $call( $lead, 'GET', '/xp/v1/sprints' ); } ), $cost( function () use ( $needs, $client ) { $needs( $client ); } ) );
    for ( $i = 0; $i < 18; $i++ ) { $sids[] = $i % 2 ? $agree( $lead, $client ) : $table( $lead, $client ); }
    $many = array( $cost( function () use ( $call, $lead ) { $call( $lead, 'GET', '/xp/v1/sprints' ); } ), $cost( function () use ( $needs, $client ) { $needs( $client ); } ) );
    $res['queries'] = array( $few, $many );

    // Taking someone's personal data out leaves the record whole.
    wp_update_user( array( 'ID' => $client, 'user_email' => 'x8109@example.test' ) );
    $post( $client, $two, '/disputes', array( 'subject_type' => 'pact', 'reason' => 'Private words' ) );
    $exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() ); $erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
    $x = call_user_func( $exporters['xophz-hog-pacts']['callback'], 'x8109@example.test', 1 );
    $res['export'] = array( $x['done'], false !== strpos( wp_json_encode( $x['data'] ), 'Name Typed' ), false !== strpos( wp_json_encode( $x['data'] ), 'Private words' ) );
    $e = call_user_func( $erasers['xophz-hog-pacts']['callback'], 'x8109@example.test', 1 );
    $seat = $get( $lead, $two, '/terms' )['data']['seats'][1];
    $res['erase'] = array( $e['items_removed'], $e['done'], $seat['typed_name'], $seat['sealed'], $get( $lead, $two, '/record' )['data']['disputes'][0]['reason'], $get( $lead, $two, '/chronicle/verify' )['data']['ok'], $get( $lead, $two, '/terms' )['data']['seats'][0]['typed_name'] );
  } finally { $cleanup( array( $lead, $client, $mate, $out ), $sids ); }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

describe('Pact buttons', () => {
  it('match what the server allows, for every role in every state', () => {
    assert.deepEqual(can.wrong, []);
    assert.equal(can.n, 11 * 5 * 12);
  });
  it('are the ones each person should have', () => {
    assert.deepEqual(can.seen.old, { lead: ['write_it_up'], client: [], member: [], boss: ['write_it_up'], admin: [] });
    assert.deepEqual(can.seen.draft.lead, ['edit_terms', 'offer', 'invite_seat', 'end']);
    assert.deepEqual(can.seen.waiting.client, ['seal', 'decline']);
    assert.deepEqual(can.seen.active.client, ['propose_change', 'dispute', 'end']);
    assert.deepEqual(can.seen.disputed.lead.includes('close'), false);
    for (const state of Object.keys(can.seen)) assert.deepEqual(can.seen[state].admin, []);
    assert.deepEqual(Object.values(can.seen.ended).flat(), []);
  });
});

describe('Pact API', () => {
  it('describes the Pact on every Sprint', () => {
    assert.deepEqual(out.object, ['offered', 'handshake', 0, 1, { s1: false, s2: false }, { amending: false, disputed: false }]);
    assert.deepEqual(out.hidden_draft, [1, 0]);
    assert.deepEqual(out.end_shown, ['x', true]);
  });
  it('lists what waits on each person, and nobody else', () => {
    assert.deepEqual(out.seal, [[1, 0, 0, 0, 1], [1, 0, 0, 0, 1], true, 1, 'Bake a loaf', 64]);
    assert.deepEqual(out.waiting, [[0, 1, 1, 1, 3], [0, 0, 0, 0, 0], [0, 0, 0, 0, 0], [0, 0, 0, 0, 0], 'Here', 300, 'Hm']);
    assert.deepEqual(out.after_end, [0, 0, 0, 0, 0]);
  });
  it('shows no seal on an older Sprint', () => assert.deepEqual(out.old, ['closed', '', 0, [], '2026-01-02 03:04:05']));
  it('costs no more queries for twenty Pacts than for two', () => {
    assert.ok(out.queries[1][0] <= out.queries[0][0], `list: ${out.queries}`);
    assert.ok(out.queries[1][1] <= out.queries[0][1], `needs: ${out.queries}`);
  });
  it('exports and erases personal data, leaving the chain whole', () => {
    assert.deepEqual(out.export, [true, true, true]);
    assert.deepEqual(out.erase, [true, true, 'Former member', true, '', true, 'Name Typed']);
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 40).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
