/**
 * #8098: the assignee submits a Quest and someone else accepts it or sends it back; working alone
 * finishes a Quest without XP. Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/quest-acceptance.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}
  $lead = $mk( 'lead' ); $mate = $mk( 'mate' ); $client = $mk( 'client' ); $out = $mk( 'out' );
  $res  = array();
  // Signing up pays a welcome reward on some sites, so only Hall rewards are counted.
  $xp   = function ( $user ) use ( $wpdb ) {
    return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(xp_delta), 0) FROM ' . Xophz_Compass_Xp_Ledger::table_name() . " WHERE user_id = %d AND source_type LIKE 'hog\\\\_%%'", $user ) );
  };
  $heard = array();
  add_action( 'xophz_hog_quest_verified', function ( $q ) use ( &$heard ) { $heard[] = $q['id']; } );
  $times = function ( $qid ) use ( &$heard ) { return count( array_keys( $heard, $qid, true ) ); };

  try {
    $sprint = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8098' ) )['data'];
    $sid    = $sprint['id'];
    $add    = function ( $title, $assignee ) use ( $call, $lead, $sid ) {
      $quests = $call( $lead, 'POST', "/xp/v1/sprints/{$sid}/quests", array( 'title' => $title, 'assignee_id' => $assignee ) )['data']['sprint']['quests'];
      return end( $quests )['id'];
    };
    $do = function ( $as, $qid, $action, $body = array() ) use ( $call, $sid ) { return $call( $as, 'POST', "/xp/v1/sprints/{$sid}/quests/{$qid}/{$action}", $body ); };
    $find = function ( $data, $qid ) { foreach ( $data['quests'] ?? array() as $q ) { if ( $q['id'] === $qid ) { return $q; } } return array(); };
    $see  = function ( $as, $qid ) use ( $call, $sid, $find ) { return $find( $call( $as, 'GET', "/xp/v1/sprints/{$sid}" )['data'], $qid ); };
    $err  = function ( $r ) { return array( $r['status'], $r['data']['code'] ?? '' ); };
    $can  = function ( $q ) { return array_keys( array_filter( $q['can'] ?? array() ) ); };

    // Alone on the roster.
    $solo = $add( 'solo', $lead );
    $r    = $do( $lead, $solo, 'submit' );
    $q    = $find( $r['data'], $solo );
    $res['solo']       = array( $r['status'], $q['status'] ?? null, $q['self_accepted'] ?? null, ( $q['accepted_by'] ?? 0 ) === $lead, $xp( $lead ) );
    $res['solo_sprint'] = array( $r['data']['progress_percent'] ?? null, $r['data']['xp_earned'] ?? null );
    $res['solo_heard'] = $times( $solo );
    $res['roster'] = array();
    foreach ( array( array( $mate, 'member' ), array( $client, 'client_guest' ) ) as $m ) {
      $res['roster'][] = $call( $lead, 'POST', "/xp/v1/sprints/{$sid}/members", array( 'user_id' => $m[0], 'role' => $m[1] ) )['status'];
    }
    $res['solo_later'] = array( $err( $do( $mate, $solo, 'accept' ) ), $xp( $lead ) );

    // Submit, send back, submit again, accept.
    $ap  = Xophz_Compass_Xp_Sprints_Store::get_user_weekly_ap( $mate );
    $qid = $add( 'work', $mate );
    $res['open_can']         = array( $can( $see( $mate, $qid ) ), $can( $see( $lead, $qid ) ), $can( $see( $client, $qid ) ) );
    $res['accept_open']      = $err( $do( $client, $qid, 'accept' ) );
    $res['send_back_open']   = $err( $do( $client, $qid, 'send-back', array( 'reason' => 'x' ) ) );
    $res['submit_not_mine']  = $err( $do( $lead, $qid, 'submit' ) );
    $r = $do( $mate, $qid, 'submit', array( 'vault_asset_url' => 'https://example.com/v1' ) );
    $q = $find( $r['data'], $qid );
    $res['submitted']        = array( $r['status'], $q['status'] ?? null, ( $q['submitted_by'] ?? 0 ) === $mate, $q['vault_asset_url'] ?? null, $q['self_accepted'] ?? null, $xp( $mate ) );
    $res['submitted_can']    = array( $can( $see( $mate, $qid ) ), $can( $see( $lead, $qid ) ), $can( $see( $client, $qid ) ) );
    $res['submitted_ap']     = Xophz_Compass_Xp_Sprints_Store::get_user_weekly_ap( $mate ) - $ap;
    $res['submit_again']     = $err( $do( $mate, $qid, 'submit' ) );
    $res['assignee_accepts'] = $err( $do( $mate, $qid, 'accept' ) );
    $res['assignee_returns'] = $err( $do( $mate, $qid, 'send-back', array( 'reason' => 'x' ) ) );
    $res['no_reason']        = array( $err( $do( $lead, $qid, 'send-back' ) ), $err( $do( $lead, $qid, 'send-back', array( 'reason' => '  ' ) ) ), $see( $lead, $qid )['status'] );
    $q = $find( $do( $client, $qid, 'send-back', array( 'reason' => 'Wrong logo' ) )['data'], $qid );
    $res['sent_back']        = array( $q['status'] ?? null, $q['sent_back_reason'] ?? null, $can( $see( $mate, $qid ) ) );
    $q = $find( $do( $mate, $qid, 'submit', array( 'vault_asset_url' => '' ) )['data'], $qid );
    $res['resubmitted']      = array( $q['status'] ?? null, $q['sent_back_reason'] ?? null, $q['vault_asset_url'] ?? null );
    $r = $do( $client, $qid, 'accept' );
    $q = $find( $r['data'], $qid );
    $res['accepted']         = array( $r['status'], $q['status'] ?? null, ( $q['accepted_by'] ?? 0 ) === $client, $q['self_accepted'] ?? null, $xp( $mate ), $r['data']['reward'] ?? null );
    $res['accepted_can']     = array( $can( $see( $mate, $qid ) ), $can( $see( $lead, $qid ) ) );
    $res['accept_twice']     = array( $err( $do( $lead, $qid, 'accept' ) ), $xp( $mate ), $times( $qid ) );

    // A lead cannot accept their own work either, nor can work be done by a client.
    $mine = $add( 'lead work', $lead );
    $do( $lead, $mine, 'submit' );
    $res['lead_own'] = array( $err( $do( $lead, $mine, 'accept' ) ), $see( $lead, $mine )['status'] );
    $anyone = $add( 'anyone', 0 );
    $res['client_submits'] = $err( $do( $client, $anyone, 'submit' ) );
    $q = $find( $do( $mate, $anyone, 'submit' )['data'], $anyone );
    $res['taken'] = array( $q['status'] ?? null, ( $q['assignee_id'] ?? 0 ) === $mate );

    // Two people accepting at once: the second answer arrives just before the first one's update.
    $race = $anyone; $second = null; $before = $xp( $mate );
    $slip = function ( $sql ) use ( &$second, &$slip, $do, $client, $lead, $race, $t ) {
      if ( null === $second && 0 === strpos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, $t['quests'] ) ) {
        $second = false;
        $second = $do( $client, $race, 'accept' )['status'];
        wp_set_current_user( $lead );
      }
      return $sql;
    };
    add_filter( 'query', $slip );
    $first = $err( $do( $lead, $race, 'accept' ) );
    remove_filter( 'query', $slip );
    $res['race'] = array( $first, $second, $xp( $mate ) - $before, $times( $race ) );

    // The old /verify route: the assignee submits, anyone else accepts.
    $via = $add( 'via verify', $mate );
    $res['verify'] = array();
    foreach ( array( $lead, $mate, $lead ) as $as ) { $r = $do( $as, $via, 'verify' ); $res['verify'][] = $find( $r['data'], $via )['status'] ?? $r['status']; }
    $free = $add( 'free verify', 0 );
    $q    = $find( $do( $lead, $free, 'verify' )['data'], $free );
    $res['verify_unassigned'] = array( $q['status'] ?? null, ( $q['assignee_id'] ?? 0 ) === $lead );

    // Strangers, unknown Quests, and a Quest verified before this existed.
    $res['stranger'] = array_map( function ( $a ) use ( $do, $out, $mine ) { return $do( $out, $mine, $a, array( 'reason' => 'x' ) )['status']; }, array( 'submit', 'accept', 'send-back', 'verify' ) );
    $res['unknown']  = array_map( function ( $a ) use ( $do, $lead ) { return $do( $lead, 'nope', $a, array( 'reason' => 'x' ) )['status']; }, array( 'submit', 'accept', 'send-back' ) );
    $old = Xophz_Compass_Xp_Sprints_Store::uuid();
    $wpdb->insert( $t['quests'], array( 'id' => $old, 'sprint_id' => $sid, 'assignee_id' => $lead, 'title' => 'old', 'status' => 'verified' ) );
    $q = $see( $lead, $old );
    $res['old'] = array( $q['status'], $q['self_accepted'] ?? null, $can( $q ), $err( $do( $mate, $old, 'accept' ) ) );
  } finally {
    $sids = $wpdb->get_col( $wpdb->prepare( "SELECT sprint_id FROM {$t['sprint_members']} WHERE user_id = %d", $lead ) );
    $cleanup( array( $lead, $mate, $client, $out ), $sids );
  }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

const SELF = [403, 'own_quest'];
const REVIEW = ['accept', 'send_back'];

describe('Submitting a Quest', () => {
  it('waits for someone else and pays nothing yet', () => {
    assert.deepStrictEqual(out.submitted, [200, 'submitted', true, 'https://example.com/v1', false, 0]);
  });
  it('is only for the assignee, once', () => {
    assert.deepStrictEqual(out.submit_not_mine, [403, 'forbidden']);
    assert.deepStrictEqual(out.submit_again, [409, 'already_submitted']);
    assert.deepStrictEqual(out.client_submits, [403, 'forbidden']);
  });
  it('takes an unassigned Quest', () => {
    assert.deepStrictEqual(out.taken, ['submitted', true]);
  });
  it('still counts as open work for weekly AP', () => {
    assert.strictEqual(out.submitted_ap, 10);
  });
});

describe('Accepting a Quest', () => {
  it('by a client pays the assignee once', () => {
    assert.deepStrictEqual(out.roster, [200, 200]);
    assert.deepStrictEqual(out.accepted, [200, 'verified', true, false, 75, { paid_xp: 75, capped: false }]);
    assert.deepStrictEqual(out.accept_twice, [[409, 'not_submitted'], 75, 1]);
  });
  it('is refused for your own work, even as lead', () => {
    assert.deepStrictEqual(out.assignee_accepts, SELF);
    assert.deepStrictEqual(out.lead_own, [SELF, 'submitted']);
  });
  it('needs a submitted Quest', () => {
    assert.deepStrictEqual(out.accept_open, [409, 'not_submitted']);
  });
  it('by two people at once pays and notifies once', () => {
    assert.deepStrictEqual(out.race, [[409, 'not_submitted'], 200, 75, 1]);
  });
});

describe('Sending a Quest back', () => {
  it('needs a reason, a submitted Quest and someone else', () => {
    assert.deepStrictEqual(out.no_reason, [[400, 'missing_reason'], [400, 'missing_reason'], 'submitted']);
    assert.deepStrictEqual(out.send_back_open, [409, 'not_submitted']);
    assert.deepStrictEqual(out.assignee_returns, SELF);
  });
  it('shows the reason until it is submitted again, keeping the link', () => {
    assert.deepStrictEqual(out.sent_back, ['in_progress', 'Wrong logo', ['submit']]);
    assert.deepStrictEqual(out.resubmitted, ['submitted', '', 'https://example.com/v1']);
  });
});

describe('Working alone', () => {
  it('finishes the Quest, counts as progress and pays nothing', () => {
    assert.deepStrictEqual(out.solo, [200, 'verified', true, true, 0]);
    assert.deepStrictEqual(out.solo_sprint, [100, 0]);
    assert.strictEqual(out.solo_heard, 1);
  });
  it('cannot be turned into XP by someone who joins later', () => {
    assert.deepStrictEqual(out.solo_later, [[409, 'not_submitted'], 0]);
  });
});

describe('What each viewer can do', () => {
  it('follows the status and their part in it', () => {
    assert.deepStrictEqual(out.open_can, [['submit'], [], []]);
    assert.deepStrictEqual(out.submitted_can, [[], REVIEW, REVIEW]);
    assert.deepStrictEqual(out.accepted_can, [[], []]);
  });
  it('is nothing for strangers, and unknown Quests are 404', () => {
    assert.deepStrictEqual(out.stranger, [404, 404, 404, 404]);
    assert.deepStrictEqual(out.unknown, [404, 404, 404]);
  });
});

describe('Older apps and older Quests', () => {
  it('verify submits for the assignee and accepts for anyone else', () => {
    assert.deepStrictEqual(out.verify, [409, 'submitted', 'verified']);
    assert.deepStrictEqual(out.verify_unassigned, ['submitted', true]);
  });
  it('leaves Quests verified before this as they were', () => {
    assert.deepStrictEqual(out.old, ['verified', false, [], [409, 'not_submitted']]);
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 30).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
