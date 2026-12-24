/**
 * #8100: outsiders do not get a party's invite code, check-ins or matches, and Family and Company
 * parties are unlisted. Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/party-privacy.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, runWp } from './lib/wp-live.mjs';

// Three runs, because one would pass the helper's time limit on a slow machine.
const run = (names, body) => runWp(`${PHP_HELPERS}
  $pids = array(); $res = array(); $u = array();
  foreach ( array( ${names.map((n) => `'${n}'`).join(', ')} ) as $name ) { $u[ $name ] = $mk( $name ); }
  extract( $u );
  if ( isset( $admin ) ) { ( new WP_User( $admin ) )->set_role( 'administrator' ); }
  $realm = 'x8100-' . wp_rand();
  try {
    $new = function ( $archetype, $realm ) use ( $call, $lead, &$pids ) {
      $d = $call( $lead, 'POST', '/xp/v1/parties', array( 'title' => "x8100 {$archetype}", 'archetype' => $archetype, 'realm' => $realm ) )['data'];
      $pids[] = $d['id'];
      return $d;
    };
    $list = function ( $as ) use ( $call, $realm ) {
      $rows = array();
      foreach ( $call( $as, 'GET', '/xp/v1/parties' )['data']['parties'] as $p ) { if ( $realm === $p['realm'] ) { $rows[ $p['id'] ] = $p; } }
      return $rows;
    };
    $secrets = function ( $p ) { return array( $p['invite_code'] ?? null, count( $p['checkins'] ?? array( 1 ) ), count( $p['matches'] ?? array( 1 ) ), count( $p['standings'] ?? array( 1 ) ) ); };
    $flags   = function ( $p ) { return array( $p['is_member'] ?? null, $p['unlisted'] ?? null ); };
    $event   = function ( $p, $title ) { foreach ( $p['events'] ?? array() as $e ) { if ( $title === $e['title'] ) { return $e; } } return null; };
    $titles  = function ( $p ) { $t = wp_list_pluck( $p['events'] ?? array(), 'title' ); sort( $t ); return $t; };
    $err     = function ( $r ) { return array( $r['status'], $r['data']['code'] ?? '' ); };
${body}
  } finally {
    $cleanup( array_values( $u ), array(), $pids );
  }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

const open = run(['lead', 'mate', 'out', 'admin'], `
    $open = $new( 'gaming', $realm );
    $oid  = $open['id'];
    $call( $mate, 'POST', "/xp/v1/parties/{$oid}/join", array() );
    $call( $mate, 'POST', "/xp/v1/parties/{$oid}/checkin", array( 'note' => 'private note' ) );
    $call( $mate, 'POST', "/xp/v1/parties/{$oid}/matches", array( 'game' => 'Chess', 'winner_id' => $mate ) );
    $when = array( 'soon' => gmdate( 'c', time() + DAY_IN_SECONDS ), 'just started' => gmdate( 'c', time() - 5 * HOUR_IN_SECONDS ), 'over' => gmdate( 'c', time() - 7 * HOUR_IN_SECONDS ), 'undated' => '', 'site time' => wp_date( 'Y-m-d\\\\TH:i', time() - 5 * HOUR_IN_SECONDS ), 'site time over' => wp_date( 'Y-m-d\\\\TH:i', time() - 7 * HOUR_IN_SECONDS ) );
    foreach ( $when as $title => $starts ) {
      $call( $lead, 'POST', "/xp/v1/parties/{$oid}/events", array( 'title' => $title, 'starts_at' => $starts, 'location' => '1 Secret St', 'notes' => 'gate code' ) );
    }
    $soon = $event( $list( $lead )[ $oid ], 'soon' );
    $call( $mate, 'POST', "/xp/v1/parties/{$oid}/events/{$soon['id']}/rsvp", array( 'status' => 'maybe' ) );

    $anon = $call( 0, 'GET', '/xp/v1/parties' )['data']['parties'];
    $res['anon_leaks'] = count( array_filter( $anon, function ( $p ) use ( $secrets ) { return array( '', 0, 0, 0 ) !== $secrets( $p ); } ) );
    $res['anon_seen']  = count( $anon ) > 0;
    foreach ( array( 'anon' => 0, 'out' => $out ) as $who => $uid ) {
      $p = $list( $uid )[ $oid ] ?? array();
      $e = $event( $p, 'soon' ) ?? array();
      $res[ $who ] = array( 'secrets' => $secrets( $p ), 'flags' => $flags( $p ), 'titles' => $titles( $p ), 'members' => count( $p['members'] ?? array() ), 'event' => array( $e['location'] ?? null, $e['notes'] ?? null, $e['created_by'] ?? null, $e['going_ids'] ?? null, $e['maybe_ids'] ?? null, $e['going_count'] ?? null, $e['maybe_count'] ?? null ) );
    }
    foreach ( array( 'lead' => $lead, 'mate' => $mate, 'admin' => $admin ) as $who => $uid ) {
      $p = $list( $uid )[ $oid ];
      $e = $event( $p, 'soon' );
      $res[ $who ] = array( 'secrets' => array( $open['invite_code'] === $p['invite_code'] ) + $secrets( $p ), 'flags' => $flags( $p ), 'events' => count( $p['events'] ), 'event' => array( $e['location'], $e['notes'], $e['created_by'] === $lead, $e['going_ids'] === array( $lead ), $e['maybe_ids'] === array( $mate ), $e['going_count'] ?? null, $e['maybe_count'] ?? null ) );
    }
    $res['note'] = $list( $mate )[ $oid ]['checkins'][0]['note'];

    // Every write an outsider can still reach.
    $r = $call( $out, 'POST', "/xp/v1/parties/{$oid}/leave" );
    $res['out_leave'] = array( $r['status'], $secrets( $r['data'] ) );
    $r = $call( $mate, 'POST', "/xp/v1/parties/{$oid}/leave" );
    $e = $event( $r['data'], 'soon' );
    $res['left'] = array( $r['status'], $secrets( $r['data'] ), $flags( $r['data'] ), $e['location'], $e['going_ids'], $e['maybe_ids'] === array( $mate ), $titles( $r['data'] ) );
`);

const hidden = run(['lead', 'out', 'kin', 'admin'], `
    $res['unlisted'] = array();
    foreach ( array( 'family', 'company' ) as $type ) {
      $p   = $new( $type, $realm );
      $pid = $p['id'];
      $row = array( 'made' => $flags( $p ), 'seen' => array() );
      foreach ( array( 'anon' => 0, 'out' => $out, 'lead' => $lead, 'admin' => $admin ) as $who => $uid ) { $row['seen'][ $who ] = isset( $list( $uid )[ $pid ] ); }
      $row['routes'] = array();
      foreach ( array( 'join', 'leave', 'checkin', 'events', 'events/ev_x/rsvp', 'matches', 'milestones', 'milestones/ms_x/complete', 'members', "members/{$lead}/role", "members/{$lead}/remove" ) as $route ) {
        $row['routes'][ $route ] = $err( $call( $out, 'POST', "/xp/v1/parties/{$pid}/{$route}", array( 'title' => 'x', 'note' => 'x', 'game' => 'x' ) ) );
      }
      $row['routes']['update']  = $err( $call( $out, 'POST', "/xp/v1/parties/{$pid}", array( 'title' => 'x' ) ) );
      $row['routes']['missing'] = $err( $call( $out, 'POST', '/xp/v1/parties/999999999/join' ) );
      $r = $call( $kin, 'POST', '/xp/v1/parties/join-code', array( 'code' => $p['invite_code'] ) );
      $row['by_code']  = array( $r['status'], $r['data']['invite_code'] === $p['invite_code'], isset( $list( $kin )[ $pid ] ) );
      $r = $call( $kin, 'POST', "/xp/v1/parties/{$pid}/leave" );
      $row['kin_left'] = array( $r['status'], $secrets( $r['data'] ), isset( $list( $kin )[ $pid ] ) );
      $res['unlisted'][ $type ] = $row;
    }
`);

// More than one page of hidden parties sits in front of 51 listed ones.
const crowd = run(['lead', 'out'], `
    $crowd = $realm . '-crowd';
    for ( $i = 0; $i < 111; $i++ ) {
      $id = wp_insert_post( array( 'post_type' => Xophz_Compass_Xp_Parties::CPT, 'post_status' => 'publish', 'post_author' => $lead, 'post_title' => 'x8100 crowd', 'post_date' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - $i * 60 ) ) );
      $pids[] = $id;
      update_post_meta( $id, Xophz_Compass_Xp_Parties::META_REALM, $crowd );
      update_post_meta( $id, Xophz_Compass_Xp_Party_Sessions::META_ARCHETYPE, $i < 60 ? 'family' : 'builder' );
    }
    wp_set_current_user( $out );
    $q = new WP_REST_Request( 'GET', '/xp/v1/parties' );
    $q->set_param( 'realm', $crowd );
    $r = rest_do_request( $q );
    $ids = wp_list_pluck( $r->get_data()['parties'], 'id' );
    $res['crowd'] = array( count( $ids ), count( array_unique( $ids ) ), array_values( array_unique( wp_list_pluck( $r->get_data()['parties'], 'archetype' ) ) ) );
    $res['cache'] = $r->get_headers()['Cache-Control'] ?? '';
`);

const out = { ...open, ...hidden, ...crowd };

const NONE = ['', 0, 0, 0];
const UPCOMING = ['just started', 'site time', 'soon', 'undated'];

describe('Party privacy (#8100)', () => {
  it('gives a signed-out visitor no code, check-in, match or standing on any party', () => {
    assert.strictEqual(out.anon_seen, true);
    assert.strictEqual(out.anon_leaks, 0);
  });

  it('still lists a public party for outsiders, with its members', () => {
    for (const who of ['anon', 'out']) {
      assert.deepStrictEqual(out[who].secrets, NONE, who);
      assert.deepStrictEqual(out[who].flags, [false, false], who);
      assert.strictEqual(out[who].members, 2, who);
    }
  });

  it('shows outsiders upcoming events only, counted but without place, notes or names', () => {
    for (const who of ['anon', 'out']) {
      assert.deepStrictEqual(out[who].titles, UPCOMING, who);
      assert.deepStrictEqual(out[who].event, ['', '', 0, [], [], 1, 1], who);
    }
  });

  it('shows members, the leader and admins everything', () => {
    for (const who of ['lead', 'mate', 'admin']) {
      assert.deepStrictEqual(out[who].secrets, [true, 1, 1, 2], who);
      assert.deepStrictEqual(out[who].flags, [who !== 'admin', false], who);
      assert.strictEqual(out[who].events, 6, who);
      assert.deepStrictEqual(out[who].event, ['1 Secret St', 'gate code', true, true, true, 1, 1], who);
    }
    assert.strictEqual(out.note, 'private note');
  });

  it('answers leaving with the outsider view, keeping only your own RSVP', () => {
    assert.deepStrictEqual(out.out_leave, [200, NONE]);
    assert.deepStrictEqual(out.left, [200, NONE, [false, false], '', [], true, UPCOMING]);
  });

  it('lists Family and Company parties only for members and admins', () => {
    for (const type of ['family', 'company']) {
      assert.deepStrictEqual(out.unlisted[type].made, [true, true], type);
      assert.deepStrictEqual(out.unlisted[type].seen, { anon: false, out: false, lead: true, admin: true }, type);
    }
  });

  it('answers every id route on an unlisted party like a party that does not exist', () => {
    for (const type of ['family', 'company']) {
      for (const [route, got] of Object.entries(out.unlisted[type].routes)) {
        assert.deepStrictEqual(got, [404, 'party_not_found'], `${type} ${route}`);
      }
    }
  });

  it('lets the invite code in, and hides the party again after leaving', () => {
    for (const type of ['family', 'company']) {
      assert.deepStrictEqual(out.unlisted[type].by_code, [200, true, true], type);
      assert.deepStrictEqual(out.unlisted[type].kin_left, [200, NONE, false], type);
    }
  });

  it('fills the list with 50 visible parties when hidden ones come first', () => {
    assert.deepStrictEqual(out.crowd, [50, 50, ['builder']]);
  });

  it('tells caches not to keep the list', () => {
    assert.ok(out.cache.includes('no-store'), out.cache);
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 6).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
