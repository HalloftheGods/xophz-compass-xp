/**
 * #8101: party rewards pay once. Joining pays once ever, checking in and creating once a site day,
 * and a milestone only when someone other than its author completes it.
 * Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/party-rewards.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, runWp } from './lib/wp-live.mjs';

// Two runs, because one could pass the helper's time limit on a slow machine.
const run = (body) => runWp(`${PHP_HELPERS}
  // Settings are filtered for this process only, so the site's own are never touched.
  $customers_earn = true;
  $settings = function ( $s ) use ( &$customers_earn ) {
    $s = is_array( $s ) ? $s : array();
    $s['commerce'] = array_merge( (array) ( $s['commerce'] ?? array() ), array( 'allow_standard_customers' => $customers_earn ) );
    return $s;
  };
  add_filter( 'option_xp_system_settings', $settings );
  add_filter( 'default_option_xp_system_settings', $settings );

  $lead = $mk( 'lead' ); $mate = $mk( 'mate' );
  $pids = array(); $res = array();
  $ledger = Xophz_Compass_Xp_Ledger::table_name();
  $have = function ( $user ) { $s = Xophz_Compass_Xp_Players::get_user_stats( $user ); return array( (int) $s['total_xp'], (int) $s['total_gp'] ); };
  $stat = function ( $user, $slug ) { return (int) get_user_meta( $user, '_xp_s' . get_current_blog_id() . '_stat_' . $slug, true ); };
  // XP and GP the people gained while $do ran.
  $gain = function ( $users, $do ) use ( $have ) {
    $was = array_map( $have, $users );
    $do();
    return array_map( function ( $u, $w ) use ( $have ) { $n = $have( $u ); return array( $n[0] - $w[0], $n[1] - $w[1] ); }, $users, $was );
  };
  $new = function ( $body = array() ) use ( $call, $lead, &$pids ) {
    $d = $call( $lead, 'POST', '/xp/v1/parties', $body + array( 'title' => 'x8101' ) )['data'];
    $pids[] = $d['id'];
    return $d;
  };
  $post = function ( $as, $pid, $route, $body = array() ) use ( $call ) { return $call( $as, 'POST', "/xp/v1/parties/{$pid}/{$route}", $body ); };
  try {
${body}
  } finally {
    $cleanup( array( $lead, $mate ), array(), $pids );
  }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

const daily = run(`
    $a = array(); $b = array();
    $res['create'] = array( $gain( array( $lead ), function () use ( $new, &$a ) { $a = $new(); } ), $gain( array( $lead ), function () use ( $new, &$b ) { $b = $new(); } ), $stat( $lead, 'parties_created' ) );
    $join  = function ( $pid ) use ( $post, $mate ) { return function () use ( $post, $mate, $pid ) { $post( $mate, $pid, 'join' ); }; };
    $code  = function ( $p ) use ( $call, $mate ) { return function () use ( $call, $mate, $p ) { $call( $mate, 'POST', '/xp/v1/parties/join-code', array( 'code' => $p['invite_code'] ) ); }; };
    $res['join']   = array( $gain( array( $mate ), $join( $a['id'] ) ) );
    $post( $mate, $a['id'], 'leave' );
    $res['join'][] = $gain( array( $mate ), $join( $a['id'] ) );
    $post( $mate, $a['id'], 'leave' );
    $res['join'][] = $gain( array( $mate ), $code( $a ) );
    $res['joined'] = $stat( $mate, 'parties_joined' );
    $res['other']  = array( $gain( array( $mate ), $code( $b ) ), $stat( $mate, 'parties_joined' ) );
    $check = function ( $pid, $note ) use ( $post, $mate, &$notes ) { return function () use ( $post, $mate, $pid, $note, &$notes ) { $notes = array_column( $post( $mate, $pid, 'checkin', array( 'note' => $note ) )['data']['checkins'], 'note' ); }; };
    $notes = array();
    $res['checkin'] = array( $gain( array( $mate ), $check( $a['id'], 'one' ) ), $gain( array( $mate ), $check( $a['id'], 'two' ) ), $notes, $gain( array( $mate ), $check( $b['id'], 'elsewhere' ) ) );
    // Yesterday's payment does not stop today's.
    $day = current_time( 'Y-m-d' );
    $key = 'hog_checkin_party_' . get_current_blog_id() . "_{$a['id']}_{$mate}_";
    $res['moved'] = $wpdb->update( $ledger, array( 'idempotency_key' => $key . '2000-01-01' ), array( 'idempotency_key' => $key . $day ) );
    $res['next_day'] = $gain( array( $mate ), $check( $a['id'], 'tomorrow' ) );
    // The plan rule: someone who does not earn XP still gets GP, once.
    $customers_earn = false;
    $c = $new();
    $res['no_plan'] = array( $gain( array( $mate ), $join( $c['id'] ) ) );
    $post( $mate, $c['id'], 'leave' );
    $res['no_plan'][] = $gain( array( $mate ), $join( $c['id'] ) );`);

const milestones = run(`
    $p   = $new( array( 'milestones' => array( array( 'title' => 'first', 'tier' => 'small' ), array( 'title' => 'second', 'tier' => 'medium' ) ) ) );
    $pid = $p['id'];
    $ids = function ( $d ) { return array_column( $d['milestones'], 'id', 'title' ); };
    $ms  = $ids( $p );
    $res['added_by'] = array( array_column( $p['milestones'], 'added_by' ) === array( $lead, $lead ) );
    $both = array( $lead, $mate );
    $last = null;
    $done = function ( $as, $mid ) use ( $post, $pid, &$last ) { return function () use ( $post, $as, $pid, $mid, &$last ) { $last = $post( $as, $pid, "milestones/{$mid}/complete" ); }; };
    $state = function ( $mid ) use ( &$last ) { foreach ( $last['data']['milestones'] as $m ) { if ( $mid === $m['id'] ) { return array( $last['status'], $m['completed'] ); } } return null; };
    $add = function ( $as, $title, $tier = 'small' ) use ( $post, $pid, $ids ) { $d = $post( $as, $pid, 'milestones', array( 'title' => $title, 'tier' => $tier ) )['data']; $m = end( $d['milestones'] ); return array( $m['id'], $m['added_by'] ?? null ); };

    // Alone: even a milestone with another author pays nothing.
    $solo = $add( $lead, 'solo' )[0];
    $list = get_post_meta( $pid, Xophz_Compass_Xp_Parties::META_MILESTONES, true );
    foreach ( $list as &$m ) { if ( $solo === $m['id'] ) { $m['added_by'] = $mate; } }
    unset( $m );
    update_post_meta( $pid, Xophz_Compass_Xp_Parties::META_MILESTONES, $list );
    $res['alone'] = array( $gain( $both, $done( $lead, $solo ) ), $state( $solo ) );

    $post( $mate, $pid, 'join' );
    $mine = $add( $lead, 'mine' )[0];
    $res['own']     = array( $gain( $both, $done( $lead, $mine ) ), $state( $mine ), $stat( $lead, 'shipped' ) );
    $res['other']   = array( $gain( $both, $done( $mate, $ms['first'] ) ), $state( $ms['first'] ), $stat( $lead, 'shipped' ), $stat( $mate, 'shipped' ) );
    $res['again']   = $gain( $both, $done( $mate, $ms['first'] ) );
    $theirs = $add( $mate, 'theirs' );
    $res['added_by'][] = $theirs[1] === $mate;
    $res['member_own'] = array( $gain( $both, $done( $mate, $theirs[0] ) ), $state( $theirs[0] ) );
    $theirs = $add( $mate, 'theirs too', 'boss' )[0];
    $res['by_lead'] = $gain( $both, $done( $lead, $theirs ) );

    // Milestones from before authors were kept count as the leader's.
    $old = array( $add( $mate, 'old one' )[0], $add( $mate, 'old two' )[0] );
    $list = array_map( function ( $m ) use ( $old ) { if ( in_array( $m['id'], $old, true ) ) { unset( $m['added_by'] ); } return $m; }, get_post_meta( $pid, Xophz_Compass_Xp_Parties::META_MILESTONES, true ) );
    update_post_meta( $pid, Xophz_Compass_Xp_Parties::META_MILESTONES, $list );
    $res['old'] = array( $gain( $both, $done( $lead, $old[0] ) ), $gain( $both, $done( $mate, $old[1] ) ) );

    // Reopening a paid milestone in the data does not pay twice.
    $list = array_map( function ( $m ) use ( $ms ) { if ( $ms['first'] === $m['id'] ) { $m['completed'] = false; } return $m; }, get_post_meta( $pid, Xophz_Compass_Xp_Parties::META_MILESTONES, true ) );
    update_post_meta( $pid, Xophz_Compass_Xp_Parties::META_MILESTONES, $list );
    $shipped = $stat( $mate, 'shipped' );
    $res['reopened'] = array( $gain( $both, $done( $mate, $ms['first'] ) ), $stat( $mate, 'shipped' ) - $shipped );`);

const NOTHING = [0, 0];

describe('Party rewards pay once (#8101)', () => {
  it('pays for joining once ever, by id or by code, and counts it once', () => {
    assert.deepStrictEqual(daily.join, [[[25, 10]], [NOTHING], [NOTHING]]);
    assert.strictEqual(daily.joined, 1);
    assert.deepStrictEqual(daily.other, [[[25, 10]], 2], 'another party pays');
  });

  it('pays a check-in once a day per party and keeps every note', () => {
    assert.deepStrictEqual(daily.checkin, [[[15, 5]], [NOTHING], ['one', 'two'], [[15, 5]]]);
    assert.strictEqual(daily.moved, 1, 'the key holds the site day');
    assert.deepStrictEqual(daily.next_day, [[15, 5]]);
  });

  it('pays for creating a party once a day and still counts both', () => {
    assert.deepStrictEqual(daily.create, [[[50, 25]], [NOTHING], 2]);
  });

  it('gives someone whose plan earns no XP only the GP, once', () => {
    assert.deepStrictEqual(daily.no_plan, [[[0, 10]], [NOTHING]]);
  });

  it('keeps who added each milestone', () => {
    assert.deepStrictEqual(milestones.added_by, [true, true]);
  });

  it('completes your own milestone without paying anyone', () => {
    assert.deepStrictEqual(milestones.own, [[NOTHING, NOTHING], [200, true], 0]);
    assert.deepStrictEqual(milestones.member_own, [[NOTHING, NOTHING], [200, true]]);
  });

  it('pays nothing in a party of one', () => {
    assert.deepStrictEqual(milestones.alone, [[NOTHING, NOTHING], [200, true]]);
  });

  it('pays every member once when someone else completes it', () => {
    assert.deepStrictEqual(milestones.other, [[[50, 25], [50, 25]], [200, true], 1, 1]);
    assert.deepStrictEqual(milestones.again, [NOTHING, NOTHING]);
    assert.deepStrictEqual(milestones.by_lead, [[400, 200], [400, 200]]);
    assert.deepStrictEqual(milestones.reopened, [[NOTHING, NOTHING], 0]);
  });

  it('treats a milestone with no recorded author as the leader\'s', () => {
    assert.deepStrictEqual(milestones.old, [[NOTHING, NOTHING], [[50, 25], [50, 25]]]);
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 14).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
