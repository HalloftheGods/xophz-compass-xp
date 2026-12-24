/**
 * #8105: every change to a Pact is written to its Chronicle, a numbered chain that shows tampering.
 * Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/pact-chronicle.test.mjs`, or through run-tests.mjs.
 */

import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, runWp } from './lib/wp-live.mjs';

const C = 'Xophz_Compass_Xp_Pacts_Chronicle';

const made = runWp(`${PHP_HELPERS}
  $lead = $mk( 'lead' );
  $sid  = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8105' ) )['data']['id'];
  echo "\\nJSON:" . wp_json_encode( array( 'lead' => $lead, 'sid' => $sid ) ) . "\\n";`);

/** Two processes append at the same moment. The first holds the row for a second. */
const append = (note, hold) => new Promise((resolve) => {
  const code = `${C}::transact( '${made.sid}', function () { ${C}::append( '${made.sid}', ${made.lead}, 'checkin', array( 'checkin_id' => '${note}' ) ); sleep( ${hold} ); return true; } );`;
  spawn('docker', ['exec', 'u-wordpress', 'wp', '--allow-root', 'eval', code]).on('close', resolve);
});
const exits = await Promise.all([append('a', 1), append('b', 1)]);

const out = runWp(`${PHP_HELPERS}
  $lead = ${made.lead}; $sid = '${made.sid}'; $out = $mk( 'out' ); $res = array();
  $p   = Xophz_Compass_Xp_Pacts_Schema::table_names();
  $ok  = function () use ( $sid ) { $v = ${C}::verify( $sid ); return array( $v['ok'], $v['broken_at'], $v['count'] ); };
  $old = '';
  try {
    $list = ${C}::list( $sid, 0, 50 );
    $res['parallel'] = array( wp_list_pluck( $list, 'seq' ), array_unique( wp_list_pluck( $list, 'type' ) ), $ok() );

    try { ${C}::append( $sid, $lead, 'checkin', array() ); $res['outside'] = 'allowed'; } catch ( Throwable $e ) { $res['outside'] = 'threw'; }
    $r = ${C}::transact( $sid, function () use ( $sid, $lead ) { ${C}::append( $sid, $lead, 'made_up', array() ); } );
    $res['unknown_type'] = array( is_wp_error( $r ), $ok() );
    $r = ${C}::transact( $sid, function () use ( $sid, $lead ) { ${C}::append( $sid, $lead, 'checkin', array() ); return new WP_Error( 'nope', 'x', array( 'status' => 409 ) ); } );
    $res['error_after'] = array( $r->get_error_code(), $ok() );
    $r = ${C}::transact( 'missing', function () { return 1; } );
    $res['missing'] = $r->get_error_data()['status'];

    // A failed event takes the change it describes with it.
    $wpdb->suppress_errors( true );
    $break = function ( $q ) use ( $p ) { return 0 === strpos( $q, "INSERT INTO \`{$p['events']}\`" ) ? 'broken sql' : $q; };
    add_filter( 'query', $break );
    $r = ${C}::transact( $sid, function () use ( $sid, $lead, $wpdb, $t ) {
      $wpdb->update( $t['sprints'], array( 'title' => 'changed' ), array( 'id' => $sid ) );
      ${C}::append( $sid, $lead, 'checkin', array() );
      return true;
    } );
    remove_filter( 'query', $break );
    $res['event_fails'] = array( is_wp_error( $r ), $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$t['sprints']} WHERE id = %s", $sid ) ) );

    // What the check notices.
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p['events']} WHERE sprint_id = %s AND seq = 2", $sid ), ARRAY_A );
    $wpdb->update( $p['events'], array( 'payload_json' => '{"checkin_id":"z"}' ), array( 'sprint_id' => $sid, 'seq' => 2 ) );
    $res['edited'] = $ok();
    $wpdb->delete( $p['events'], array( 'sprint_id' => $sid, 'seq' => 2 ) );
    $res['deleted'] = $ok();
    $wpdb->insert( $p['events'], $row );
    $res['restored'] = $ok();
    $last = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p['events']} WHERE sprint_id = %s AND seq = 3", $sid ), ARRAY_A );
    $wpdb->delete( $p['events'], array( 'sprint_id' => $sid, 'seq' => 3 ) );
    $res['tail'] = $ok();
    $wpdb->insert( $p['events'], $last );

    // A Sprint from before Pacts opens its Chronicle once.
    $old = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8105 old' ) )['data']['id'];
    $wpdb->delete( $p['events'], array( 'sprint_id' => $old ) );
    $wpdb->update( $t['sprints'], array( 'chronicle_seq' => 0, 'chronicle_hash' => '' ), array( 'id' => $old ) );
    $call( $lead, 'GET', "/xp/v1/sprints/{$old}/chronicle" );
    $r = $call( $lead, 'GET', "/xp/v1/sprints/{$old}/chronicle" );
    $res['opened'] = array( $r['status'], wp_list_pluck( $r['data']['events'], 'type' ) );

    $res['routes'] = array( $call( $lead, 'GET', "/xp/v1/sprints/{$sid}/chronicle/verify" )['data']['ok'], $call( $out, 'GET', "/xp/v1/sprints/{$sid}/chronicle" )['status'], $call( $out, 'GET', "/xp/v1/sprints/{$sid}/chronicle/verify" )['status'] );
    $a = ${C}::canonical_json( array( 'b' => 1, 'a' => array( 'd' => 'é/😀', 'c' => array( 2, 1 ) ) ) );
    $res['canonical'] = $a;
  } finally { $cleanup( array( $lead, $out ), array_filter( array( $sid, $old ) ) ); }
  $res['left'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p['events']} WHERE sprint_id IN ( %s, %s )", $sid, $old ) );
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

describe('Pact Chronicle', () => {
  it('numbers events in order even when two arrive at once', () => {
    assert.deepEqual(exits, [0, 0]);
    assert.deepEqual(out.parallel[0], [3, 2, 1]);
    assert.deepEqual(out.parallel[2], [true, null, 3]);
  });
  it('writes only inside a transaction, and only known events', () => {
    assert.equal(out.outside, 'threw');
    assert.deepEqual(out.unknown_type, [true, [true, null, 3]]);
  });
  it('keeps the change and its event together', () => {
    assert.deepEqual(out.error_after, ['nope', [true, null, 3]]);
    assert.deepEqual(out.event_fails, [true, 'x8105']);
    assert.equal(out.missing, 404);
  });
  it('names the first event that was changed or removed', () => {
    assert.deepEqual(out.edited.slice(0, 2), [false, 2]);
    assert.deepEqual(out.deleted.slice(0, 2), [false, 2]);
    assert.deepEqual(out.restored, [true, null, 3]);
    assert.deepEqual(out.tail.slice(0, 2), [false, 3]);
  });
  it('opens the Chronicle of an older Sprint once', () => assert.deepEqual(out.opened, [200, ['opened']]));
  it('is only for people on the Sprint', () => assert.deepEqual(out.routes, [true, 404, 404]));
  it('writes one form of JSON', () => assert.equal(out.canonical, '{"a":{"c":[2,1],"d":"é/😀"},"b":1}'));
  it('leaves no rows behind', () => assert.equal(out.left, 0));
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error}`);
  console.log(`${results.failed} failed, ${results.passed} passed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
