/**
 * #8106: a Pact's terms are one exact document with a fingerprint, and offering fixes the version.
 * Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/pact-terms.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, PACT_HELPERS, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}${PACT_HELPERS}
  $lead = $mk( 'lead' ); $mate = $mk( 'mate' ); $out = $mk( 'out' ); $sids = array(); $res = array();
  $T = 'Xophz_Compass_Xp_Pacts_Terms';
  try {
    // One document, one fingerprint.
    $a = $T::normalise( $terms() );
    $b = $T::normalise( array_reverse( $terms() + array( 'made_up' => 1 ), true ) );
    $c = $T::normalise( $terms( array( 'summary' => 'Say it, 😀 誓い. Seal it!' ) ) );
    $d = $T::normalise( $terms( array( 'summary' => 'Say it, 😀 誓い. Seal it' ) ) );
    $res['same']  = array( $T::fingerprint( $a ) === $T::fingerprint( $b ), isset( $b['made_up'] ), $T::fingerprint( $c ) !== $T::fingerprint( $d ), strlen( $T::fingerprint( $a ) ) );
    $bad = function ( $over, $complete = true ) use ( $T, $terms ) { $r = $T::normalise( $terms( $over ), $complete ); return is_wp_error( $r ) ? array( $r->get_error_code(), $r->get_error_data()['status'], $r->get_error_data()['field'] ) : 'ok'; };
    $pr = $terms()['promises'][0];
    $res['bad'] = array(
      'by_to'    => $bad( array( 'promises' => array( array( 'to' => 's1' ) + $pr ) ) ),
      'unknown'  => $bad( array( 'promises' => array( array( 'by' => 's9' ) + $pr ) ) ),
      'one_seat' => $bad( array( 'seats' => array( array( 'id' => 's1', 'label' => 'Me' ) ), 'promises' => array() ) ),
      'twin'     => $bad( array( 'seats' => array( array( 'id' => 's1', 'label' => 'A' ), array( 'id' => 's1', 'label' => 'B' ) ) ) ),
      'negative' => $bad( array( 'money' => array( 'billing_type' => 'fixed', 'budget_cents' => -1 ) ) ),
      'too_much' => $bad( array( 'promises' => array( array( 'value_cents' => 100000001 ) + $pr ) ) ),
      'long'     => $bad( array( 'title' => str_repeat( 'é', 192 ) ) ),
      'date'     => $bad( array( 'target_date' => '2027-02-30' ) ),
      'size'     => $bad( array( 'promises' => array( array( 'size' => 'huge' ) + $pr ) ) ),
      'many'     => $bad( array( 'promises' => array_map( function ( $i ) use ( $pr ) { return array( 'id' => "p{$i}" ) + $pr; }, range( 1, 51 ) ) ) ),
      'blank'    => $bad( array( 'promises' => array( array( 'what' => ' ' ) + $pr ) ) ),
      'shape'    => $bad( array( 'seats' => 'x' ) ),
    );
    $res['draft_blank'] = array( $bad( array( 'title' => '', 'promises' => array( array( 'what' => '' ) + $pr ) ), false ), $bad( array( 'title' => str_repeat( 'é', 191 ) ) ) );

    // Starting from a kit.
    $kits = $call( $lead, 'GET', '/xp/v1/pact-kits' );
    $res['kits'] = array( $kits['status'], wp_list_pluck( $kits['data']['kits'], 'id' ), $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x', 'kit' => 'nope' ) )['status'] );
    $r = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8106', 'kit' => 'handshake', 'terms' => $terms() ) );
    $sid = $r['data']['id']; $sids[] = $sid;
    $res['created'] = array( $r['status'], $r['data']['status'], $r['data']['target_date'], count( $r['data']['quests'] ) );
    $get  = function ( $as ) use ( $call, &$sid ) { return $call( $as, 'GET', "/xp/v1/sprints/{$sid}/terms" ); };
    $post = function ( $as, $path, $body = array() ) use ( $call, &$sid ) { return $call( $as, 'POST', "/xp/v1/sprints/{$sid}{$path}", $body ); };
    $err  = function ( $r ) { return array( $r['status'], $r['data']['code'] ?? '' ); };
    $open = function ( $r ) { $o = $r['data']['open'] ?? null; return $o ? array( $o['version'], $o['state'] ) : null; };
    $g = $get( $lead );
    $res['first'] = array( $open( $g ), $g['data']['sealed'], $g['data']['open']['fingerprint'] === $T::fingerprint( $T::normalise( $terms() ) ), $g['data']['open']['terms']['summary'], $g['data']['seats'][0]['user_id'] === $lead, $g['data']['seats'][1]['user_id'] );
    $no_seat = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8106b', 'kit' => 'handshake', 'take_seat' => false ) ); $sids[] = $no_seat['data']['id'];
    $res['no_seat'] = array( array_filter( wp_list_pluck( $call( $lead, 'GET', '/xp/v1/sprints/' . $no_seat['data']['id'] . '/terms' )['data']['seats'], 'user_id' ) ), $no_seat['data']['title'] );

    // Who sees and edits a draft.
    $call( $lead, 'POST', "/xp/v1/sprints/{$sid}/members", array( 'user_id' => $mate, 'role' => 'member' ) );
    $res['roster_draft'] = array( $open( $get( $mate ) ), $get( $out )['status'], $err( $post( $mate, '/terms', $terms() ) ), $post( $out, '/terms', $terms() )['status'], $err( $post( $mate, '/terms/offer' ) ) );
    $r = $post( $lead, '/terms', $terms( array( 'title' => 'Better title' ) ) );
    $res['edited'] = array( $open( $r ), $call( $lead, 'GET', "/xp/v1/sprints/{$sid}" )['data']['title'] );
    $post( $lead, '/terms', $terms( array( 'title' => '' ) ) );
    $res['offer_blank'] = array( $err( $post( $lead, '/terms/offer' ) ), $open( $get( $lead ) ) );
    $post( $lead, '/terms', $terms() );
    $r = $post( $lead, '/terms/offer' );
    $res['offered'] = array( $r['status'], $open( $r ), $call( $lead, 'GET', "/xp/v1/sprints/{$sid}" )['data']['status'], $open( $get( $mate ) ), $err( $post( $lead, '/terms/offer' ) ) );

    // Offering fixed version 1, so the next save is version 2 and version 1 stays readable.
    $r = $post( $lead, '/terms', $terms( array( 'summary' => 'Changed' ) ) );
    $v1 = $call( $lead, 'GET', "/xp/v1/sprints/{$sid}/terms/1" );
    $res['second'] = array( $open( $r ), $call( $lead, 'GET', "/xp/v1/sprints/{$sid}" )['data']['status'], $v1['data']['state'], $v1['data']['terms']['summary'] === $terms()['summary'], $call( $lead, 'GET', "/xp/v1/sprints/{$sid}/terms/9" )['status'], $call( $mate, 'GET', "/xp/v1/sprints/{$sid}/terms/2" )['status'] );
    $post( $lead, '/terms/offer' );
    $r = $post( $lead, '/terms/withdraw' );
    $res['withdrawn'] = array( $r['status'], $open( $r ), $err( $post( $lead, '/terms/withdraw' ) ) );
    $res['direct_edit'] = array( $err( $post( $lead, '', array( 'budget_cents' => 5 ) ) ), $err( $post( $lead, '', array( 'status' => 'active' ) ) ) );
    $res['events'] = array_reverse( wp_list_pluck( $call( $lead, 'GET', "/xp/v1/sprints/{$sid}/chronicle" )['data']['events'], 'type' ) );

    // What changed between two versions.
    $res['diff'] = $T::diff( $a, $T::normalise( $terms( array( 'summary' => 'Changed', 'promises' => array( array( 'what' => 'Bake two loaves' ) + $pr, array( 'id' => 'p2', 'what' => 'Deliver' ) + $pr ) ) ) ) );
    $res['diff'] = array_map( function ( $x ) { return array( $x['path'], $x['kind'] ); }, $res['diff'] );

    // An older Sprint can be written up without changing how it runs.
    $old = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8106 old', 'budget_cents' => 5000, 'billing_type' => 'fixed', 'target_date' => '2027-03-04' ) )['data']['id']; $sids[] = $old;
    $r = $call( $lead, 'POST', "/xp/v1/sprints/{$old}/write-up" );
    $o = $r['data']['open'];
    $res['write_up'] = array( $r['status'], $o['terms']['title'], $o['terms']['money']['budget_cents'], $o['terms']['target_date'], $call( $lead, 'GET', "/xp/v1/sprints/{$old}" )['data']['status'], $call( $lead, 'POST', "/xp/v1/sprints/{$old}/write-up" )['status'], $call( $lead, 'POST', "/xp/v1/sprints/{$old}", array( 'budget_cents' => 7000 ) )['data']['budget_cents'] );
  } finally { $cleanup( array( $lead, $mate, $out ), $sids ); }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

const no = (field) => ['invalid_terms', 400, field];

describe('Pact terms', () => {
  it('gives one document one fingerprint', () => assert.deepEqual(out.same, [true, false, true, 64]));
  it('refuses terms nobody could keep, naming the field', () => {
    assert.deepEqual(out.bad, {
      by_to: no('promises.0.to'), unknown: no('promises.0.by'), one_seat: no('seats'), twin: no('seats.1.id'),
      negative: no('money.budget_cents'), too_much: no('promises.0.value_cents'), long: no('title'), date: no('target_date'),
      size: no('promises.0.size'), many: no('promises'), blank: no('promises.0.what'), shape: no('seats'),
    });
    assert.deepEqual(out.draft_blank, ['ok', 'ok']);
  });
  it('starts a draft from a kit, with a seat for its creator', () => {
    assert.deepEqual(out.kits, [200, ['handshake', 'client_project'], 400]);
    assert.deepEqual(out.created, [200, 'draft', '', 0]);
    assert.deepEqual(out.first, [[1, 'draft'], null, true, 'Say it, 😀 誓い.', true, 0]);
    assert.deepEqual(out.no_seat, [[], 'x8106b']);
  });
  it('shows and lets edit a draft only to the lead', () => {
    assert.deepEqual(out.roster_draft, [null, 404, [403, 'forbidden'], 404, [403, 'forbidden']]);
    assert.deepEqual(out.edited, [[1, 'draft'], 'Better title']);
  });
  it('fixes a version when it is offered', () => {
    assert.deepEqual(out.offer_blank, [[400, 'invalid_terms'], [1, 'draft']]);
    assert.deepEqual(out.offered, [200, [1, 'offered'], 'offered', [1, 'offered'], [409, 'nothing_to_offer']]);
    assert.deepEqual(out.second, [[2, 'draft'], 'draft', 'withdrawn', true, 404, 404]);
    assert.deepEqual(out.withdrawn, [200, [3, 'draft'], [409, 'nothing_to_withdraw']]);
  });
  it('changes what is agreed only through the terms', () => assert.deepEqual(out.direct_edit, [[409, 'pact_sealed'], [409, 'pact_sealed']]));
  it('records offers and withdrawals', () => assert.deepEqual(out.events, ['created', 'seated', 'joined', 'offered', 'withdrawn', 'offered', 'withdrawn']));
  it('lists what changed', () => assert.deepEqual(out.diff, [['summary', 'changed'], ['promises.p1.what', 'changed'], ['promises.p2', 'added']]));
  it('writes up an older Sprint from its own details', () => assert.deepEqual(out.write_up, [200, 'x8106 old', 5000, '2027-03-04', 'active', 409, 7000]));
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 40).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
