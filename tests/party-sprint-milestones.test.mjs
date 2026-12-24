/**
 * #8102: when a party has a Sprint, its unfinished milestones that match the Sprint's Quests go
 * away and its progress covers both. Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/party-sprint-milestones.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}
  $lead = $mk( 'lead' ); $mate = $mk( 'mate' ); $crew = $mk( 'crew' ); $out = $mk( 'out' );
  $pids = array(); $sids = array(); $res = array();
  $flag = 'hog_milestone_dedupe_done';
  $was_done = get_option( $flag );
  try {
    $party = function ( $titles, $as = null ) use ( $call, $lead, &$pids ) {
      $rows = array_map( function ( $x ) { return array( 'title' => $x, 'tier' => 'small' ); }, $titles );
      $d = $call( $as ?? $lead, 'POST', '/xp/v1/parties', array( 'title' => 'x8102', 'milestones' => $rows ) )['data'];
      $pids[] = $d['id'];
      return $d;
    };
    $sprint = function ( $pid, $titles, $name = 'x8102 plan' ) use ( $call, $lead, &$sids ) {
      $r = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => $name, 'party_id' => $pid, 'quests' => array_map( function ( $x ) { return array( 'title' => $x ); }, $titles ) ) );
      if ( isset( $r['data']['id'] ) ) { $sids[] = $r['data']['id']; }
      return $r;
    };
    $see   = function ( $as, $pid ) use ( $call ) { foreach ( $call( $as, 'GET', '/xp/v1/parties' )['data']['parties'] as $p ) { if ( $pid === $p['id'] ) { return $p; } } return null; };
    $left  = function ( $pid ) { return array_column( (array) get_post_meta( $pid, Xophz_Compass_Xp_Parties::META_MILESTONES, true ), 'title' ); };
    $finish = function ( $as, $p, $title ) use ( $call ) { $mid = array_column( $p['milestones'], 'id', 'title' )[ $title ]; return $call( $as, 'POST', "/xp/v1/parties/{$p['id']}/milestones/{$mid}/complete" )['data']; };

    // A and B match, C is done, "a" only looks alike.
    $p   = $party( array( 'A', 'B', 'C', 'a' ) );
    $pid = $p['id'];
    $call( $mate, 'POST', "/xp/v1/parties/{$pid}/join" );
    $finish( $lead, $p, 'C' );
    $res['before'] = array( $see( $lead, $pid )['progress'], array_key_exists( 'linked_sprint', $see( $lead, $pid ) ), $see( $lead, $pid )['linked_sprint'] ?? null );
    $s   = $sprint( $pid, array( 'A', 'B', 'C' ) )['data'];
    $res['kept']   = $left( $pid );
    $res['mixed']  = $see( $lead, $pid )['progress'];

    // C done, one of two Quests verified, nothing else left.
    $p2 = $party( array( 'A', 'B', 'C' ) );
    $finish( $lead, $p2, 'C' );
    $s2 = $sprint( $p2['id'], array( 'A', 'B' ) )['data'];
    $res['kept_two'] = $left( $p2['id'] );
    $wpdb->update( $t['quests'], array( 'status' => 'verified' ), array( 'id' => $s2['quests'][0]['id'] ) );
    $v = $see( $lead, $p2['id'] );
    $res['progress'] = $v['progress'];
    $res['summary']  = array( ( $v['linked_sprint']['id'] ?? null ) === $s2['id'], array_diff_key( $v['linked_sprint'] ?? array(), array( 'id' => 1 ) ) );

    // Who sees the link: the crew is on the Sprint only, the mate in the party only.
    $call( $lead, 'POST', "/xp/v1/sprints/{$s['id']}/members", array( 'user_id' => $crew, 'role' => 'client_guest' ) );
    $res['link'] = array();
    foreach ( array( 'lead' => $lead, 'mate' => $mate, 'crew' => $crew, 'out' => $out, 'anon' => 0 ) as $who => $uid ) {
      $l = $see( $uid, $pid )['linked_sprint'] ?? null;
      $res['link'][ $who ] = $l ? array( $l['title'], '' === $l['id'] ? '' : $l['id'] === $s['id'] ) : null;
    }

    // Finishing the last milestone does not finish a party whose Quests are open.
    $p3 = $party( array( 'A', 'own' ) );
    $s3 = $sprint( $p3['id'], array( 'A' ) )['data'];
    $res['status_open'] = $finish( $lead, $p3, 'own' )['status'];
    $wpdb->update( $t['quests'], array( 'status' => 'verified' ), array( 'sprint_id' => $s3['id'] ) );
    $d = $call( $lead, 'POST', "/xp/v1/parties/{$p3['id']}/milestones", array( 'title' => 'last' ) )['data'];
    $res['status_done'] = $finish( $lead, $d, 'last' )['status'];

    // The newest Sprint counts; archived ones do not.
    $wpdb->update( $t['sprints'], array( 'created_at' => '2020-01-01 00:00:00' ), array( 'id' => $s2['id'] ) );
    $newer = $sprint( $p2['id'], array( 'X' ), 'x8102 newer' )['data'];
    $res['newest'] = $see( $lead, $p2['id'] )['linked_sprint']['title'] ?? null;
    $wpdb->update( $t['sprints'], array( 'status' => 'archived' ), array( 'id' => $newer['id'] ) );
    $res['not_archived'] = $see( $lead, $p2['id'] )['linked_sprint']['title'] ?? null;

    // Nothing is lost when the Sprint is refused, or when a Quest fails to save.
    $theirs = $party( array( 'A', 'B' ), $mate );
    $res['refused'] = array( $sprint( $theirs['id'], array( 'A', 'B' ) )['status'], $left( $theirs['id'] ) );
    $p4 = $party( array( 'A', 'B' ) );
    $break = function ( $sql ) use ( $t ) { return 0 === strpos( ltrim( $sql ), "INSERT INTO \`{$t['quests']}\`" ) && false !== strpos( $sql, "'B'" ) ? 'x8102 broken' : $sql; };
    add_filter( 'query', $break );
    $wpdb->suppress_errors( true );
    $broken = $sprint( $p4['id'], array( 'A', 'B' ) );
    remove_filter( 'query', $break );
    $wpdb->suppress_errors( false );
    $res['failed'] = array( count( $broken['data']['quests'] ?? array() ), $left( $p4['id'] ) );

    // One query for the links, however many parties are listed.
    $count = 0;
    $spy = function ( $sql ) use ( &$count, $t ) { $count += false !== strpos( $sql, $t['sprints'] . ' ' ) ? 1 : 0; return $sql; };
    add_filter( 'query', $spy );
    $see( $lead, $pid );
    remove_filter( 'query', $spy );
    $res['queries'] = $count;

    // The one-time upgrade, on pairs linked before this. Real parties are left out of its reach.
    $old  = $party( array( 'A', 'B', 'C' ) );
    $finish( $lead, $old, 'B' );
    $lone = $party( array( 'A' ) );
    $shut = $party( array( 'A' ) );
    foreach ( array( array( $old['id'], 'active' ), array( $shut['id'], 'archived' ) ) as $pair ) {
      $o = $sprint( 0, array( 'A', 'B' ) )['data'];
      $wpdb->update( $t['sprints'], array( 'party_id' => $pair[0], 'status' => $pair[1] ), array( 'id' => $o['id'] ) );
    }
    $only = function ( $sql ) use ( $t, &$pids ) { return false !== strpos( $sql, 'q.title' ) ? str_replace( 's.party_id > 0', 's.party_id IN (' . implode( ',', $pids ) . ')', $sql ) : $sql; };
    add_filter( 'query', $only );
    $go = function () { ( new Xophz_Compass_Xp_Sprints_Schema() )->maybe_install(); };
    $all = function () use ( $left, $old, $lone, $shut ) { return array( $left( $old['id'] ), $left( $lone['id'] ), $left( $shut['id'] ) ); };
    delete_option( $flag );
    $go();
    $res['upgrade'] = $all();
    $res['flag']    = (bool) get_option( $flag );
    $d = $call( $lead, 'POST', "/xp/v1/parties/{$old['id']}/milestones", array( 'title' => 'A' ) );
    $go();
    $res['upgrade_twice'] = $all();
    remove_filter( 'query', $only );
  } finally {
    if ( $was_done ) { update_option( $flag, $was_done ); } else { delete_option( $flag ); }
    $cleanup( array( $lead, $mate, $crew, $out ), $sids, $pids );
  }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

describe('One home for party milestones (#8102)', () => {
  it('removes unfinished milestones that a new Sprint has as Quests, by exact title', () => {
    assert.deepStrictEqual(out.kept, ['C', 'a']);
    assert.deepStrictEqual(out.kept_two, ['C']);
  });

  it('keeps every milestone when the Sprint is refused or a Quest fails to save', () => {
    assert.deepStrictEqual(out.refused, [403, ['A', 'B']]);
    assert.deepStrictEqual(out.failed, [1, ['A', 'B']]);
  });

  it('counts milestones and Quests together as progress', () => {
    assert.deepStrictEqual(out.before, [25, true, null]);
    assert.strictEqual(out.mixed, 20);
    assert.strictEqual(out.progress, 67);
    assert.deepStrictEqual(out.summary, [true, { title: 'x8102 plan', quests_verified: 1, quests_total: 2, progress_percent: 50 }]);
  });

  it('links only people who can open the Sprint, and hides it from outsiders', () => {
    assert.deepStrictEqual(out.link, { lead: ['x8102 plan', true], mate: ['x8102 plan', ''], crew: ['x8102 plan', true], out: null, anon: null });
  });

  it('uses the newest Sprint that is not archived', () => {
    assert.strictEqual(out.newest, 'x8102 newer');
    assert.strictEqual(out.not_archived, 'x8102 plan');
  });

  it('keeps a party active while its Quests are open', () => {
    assert.strictEqual(out.status_open, 'active');
    assert.strictEqual(out.status_done, 'completed');
  });

  it('reads the links for the whole list in one query', () => {
    assert.strictEqual(out.queries, 1);
  });

  it('tidies parties linked before this once, and leaves the rest alone', () => {
    assert.deepStrictEqual(out.upgrade, [['B', 'C'], ['A'], ['A']]);
    assert.strictEqual(out.flag, true);
    assert.deepStrictEqual(out.upgrade_twice, [['B', 'C', 'A'], ['A'], ['A']]);
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 16).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
