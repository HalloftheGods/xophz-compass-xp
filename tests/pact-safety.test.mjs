/**
 * #8111: what the security review of Pacts checks: who each route answers, that only a person can
 * agree, that a finished Pact stays as it was, and that the record shows changed terms.
 * Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/pact-safety.test.mjs`, or through run-tests.mjs.
 */

import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, PACT_HELPERS, PACT_TABLE, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}${PACT_HELPERS}
  $lead = $mk( 'lead' ); $client = $mk( 'client' ); $mate = $mk( 'mate' ); $out = $mk( 'out' ); $as_lead = $lead; $sids = array(); $res = array();
  $p = Xophz_Compass_Xp_Pacts_Schema::table_names();
  ${PACT_TABLE}
  try {
    $sid = $sids[] = $agree( $lead, $client );
    $post( $lead, $sid, '/members', array( 'user_id' => $mate, 'role' => 'member' ) );

    // Every Pact and Sprint route, signed out and as a stranger.
    $res['signed_out'] = array(); $res['stranger'] = array(); $res['routes'] = 0;
    foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
      if ( ! preg_match( '#^/xp/v1/(sprints|pacts|pact-kits|realms|sprint-blueprints)#', $route ) ) { continue; }
      $path = str_replace( array( '(?P<id>[a-zA-Z0-9_-]+)', '(?P<version>[0-9]+)' ), array( $sid, '1' ), $route );
      $path = preg_replace( '#\\\\(\\\\?P<[a-z]+>[^)]+\\\\)#', 's1', $path );
      foreach ( $handlers as $handler ) {
        foreach ( array_keys( $handler['methods'] ) as $method ) {
          $res['routes']++;
          $status = $call( 0, $method, $path, array() )['status'];
          if ( 401 !== $status ) { $res['signed_out'][] = array( $method, $route, $status ); }
          if ( false === strpos( $route, '/sprints/(?P<id>' ) ) { continue; }
          $status = $call( $out, $method, $path, array() )['status'];
          if ( 404 !== $status ) { $res['stranger'][] = array( $method, $route, $status ); }
        }
      }
    }

    // A real key request, and an assistant working inside the person's own session.
    $two  = $sids[] = $table( $lead, $client );
    $open = $get( $lead, $two, '/terms' )['data']['open'];
    $body = array( 'version' => $open['version'], 'fingerprint' => $open['fingerprint'], 'typed_name' => 'Bot' );
    wp_set_current_user( $client );
    $r = new WP_REST_Request( 'POST', "/xp/v1/sprints/{$two}/seal" );
    $r->set_header( 'content-type', 'application/json' ); $r->set_body( wp_json_encode( $body ) );
    Xophz_Compass_Xp_Key_Scopes::bind( $r, array( 'admin:all' ) );
    $res['key'] = rest_do_request( $r )->get_data()['code'];
    register_rest_route( 'xptest/v1', '/assistant', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => function ( $r ) use ( $two, $body ) {
      $done = Xophz_Compass_Aurora_REST_Bridge::call_rest_write( array( 'method' => 'POST', 'route' => "/xp/v1/sprints/{$two}/" . $r['do'], 'payload_json' => wp_json_encode( $body + array( 'reason' => 'x' ) ) ) );
      return array( 'said' => is_wp_error( $done ) ? $done->get_error_message() : 'done' );
    } ) );
    $res['assistant'] = array();
    foreach ( array( 'seal', 'decline', 'end' ) as $do ) { $res['assistant'][] = $call( $client, 'POST', '/xptest/v1/assistant', array( 'do' => $do ) )['data']['said']; }
    $res['still_open'] = array( $get( $lead, $two )['data']['status'], array_column( $get( $lead, $two, '/terms' )['data']['seats'], 'sealed' ) );
    $res['person'] = $seal( $client, $two )['status'];

    // Owning the Realm, or leading the Pact, is not having a seat.
    $broker = $sids[] = $call( $lead, 'POST', '/xp/v1/sprints', array( 'kit' => 'handshake', 'take_seat' => false, 'terms' => $terms() ) )['data']['id'];
    $sit( $broker, $lead, $client, 's1' ); $sit( $broker, $lead, $mate, 's2' );
    $post( $lead, $broker, '/terms/offer' );
    $res['realm_owner'] = array( $get( $lead, $broker )['data']['realm']['owner_id'] === $lead, $err( $seal( $lead, $broker ) ) );

    // Amounts in the Chronicle follow who can see the ledger.
    $post( $lead, $sid, '/ledger', array( 'description' => 'Flour', 'amount_cents' => 300 ) );
    $paid = function ( $as ) use ( $get, $sid ) { return $get( $as, $sid, '/chronicle' )['data']['events'][0]['payload']['amount_cents'] ?? 'hidden'; };
    $res['amounts'] = array( $paid( $lead ), $paid( $client ), $paid( $mate ) );

    // Erasing takes the copy of a proof link too.
    wp_update_user( array( 'ID' => $lead, 'user_email' => 'x8111@example.test' ) );
    $q = $get( $lead, $sid )['data']['quests'][0]['id'];
    $post( $lead, $sid, "/quests/{$q}/submit", array( 'vault_asset_url' => 'https://example.test/private' ) );
    Xophz_Compass_Xp_Pacts_Privacy::erase( 'x8111@example.test' );
    $res['erased'] = array( false !== strpos( wp_json_encode( $get( $client, $sid )['data'] ), 'private' ), false !== strpos( wp_json_encode( $get( $client, $sid, '/record' )['data'] ), 'private' ) );

    // Changed terms show, even when their saved fingerprint is changed to match.
    $check = function () use ( $get, $lead, $sid ) { $v = $get( $lead, $sid, '/chronicle/verify' )['data']; return array( $v['ok'], $v['broken_at'] ); };
    $was   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p['terms']} WHERE sprint_id = %s AND version = 1", $sid ), ARRAY_A );
    $bad   = str_replace( 'Bake a loaf', 'Bake ten loaves', $was['terms_json'] );
    $res['before'] = $check();
    $wpdb->update( $p['terms'], array( 'terms_json' => $bad, 'fingerprint' => hash( 'sha256', $bad ) ), array( 'id' => $was['id'] ) );
    $res['changed_terms'] = $check();
    $wpdb->delete( $p['terms'], array( 'id' => $was['id'] ) );
    $res['lost_terms'] = $check();
    $wpdb->insert( $p['terms'], $was );
    $res['put_back'] = $check();

    // Finished: only putting it away is left.
    $post( $client, $sid, '/end', array( 'reason' => 'Done' ) );
    $res['finished'] = array( $err( $post( $lead, $sid, '', array( 'title' => 'archived' ) ) ), $err( $post( $lead, $sid, '', array( 'status' => 'archived', 'title' => 'x' ) ) ), $get( $lead, $sid )['data']['title'], $post( $lead, $sid, '', array( 'status' => 'archived' ) )['data']['status'] );
  } finally { $cleanup( array( $lead, $client, $mate, $out ), $sids ); }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

// The lead edits an older Sprint at the moment its new terms take effect in another process.
const late = runWp(`${PHP_HELPERS}
  $lead = $mk( 'lead' ); $sid = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'Agreed' ) )['data']['id'];
  $call( $lead, 'POST', "/xp/v1/sprints/{$sid}/write-up" );
  echo "\\nJSON:" . wp_json_encode( array( 'lead' => $lead, 'sid' => $sid ) ) . "\\n";`);
const wp = (code) => spawn('docker', ['exec', 'u-wordpress', 'wp', '--allow-root', 'eval', code]);
const lateStatus = await new Promise((resolve) => {
  let text = '';
  const sealing = wp(`Xophz_Compass_Xp_Pacts_Chronicle::transact( '${late.sid}', function () { Xophz_Compass_Xp_Pacts_Terms::update_sprint( '${late.sid}', array( 'sealed_version' => 1 ) ); fwrite( STDOUT, 'HELD' ); sleep( 6 ); return true; } );`);
  sealing.stdout.once('data', () => {
    const edit = wp(`wp_set_current_user( ${late.lead} ); $r = new WP_REST_Request( 'POST', '/xp/v1/sprints/${late.sid}' ); $r->set_header( 'content-type', 'application/json' ); $r->set_body( '{"title":"Sneaked in"}' ); echo "S" . rest_do_request( $r )->get_status();`);
    edit.stdout.on('data', (d) => { text += d; });
    edit.on('close', () => resolve(text.match(/S(\d+)/)?.[1]));
  });
});
const lateTitle = runWp(`${PHP_HELPERS}
  $title = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( '${late.sid}' )['title'];
  $cleanup( array( ${late.lead} ), array( '${late.sid}' ) );
  echo "\\nJSON:" . wp_json_encode( $title ) . "\\n";`);

const IN_PERSON = 'Sign in to the Hall to do this yourself.';

describe('Who the routes answer', () => {
  it('nobody signed out', () => {
    assert.deepEqual(out.signed_out, []);
    assert.ok(out.routes >= 40, `only ${out.routes} routes checked`);
  });
  it('strangers with 404, on every route of a Pact', () => assert.deepEqual(out.stranger, []));
});

describe('Agreeing', () => {
  it('is refused to an API key, even one that can do everything', () => assert.equal(out.key, 'key_session_required'));
  it('is refused to the Realm owner without a seat', () => assert.deepEqual(out.realm_owner, [true, [403, 'forbidden']]));
  it('is refused to an assistant acting inside the session', () => {
    assert.deepEqual(out.assistant, [IN_PERSON, IN_PERSON, IN_PERSON]);
    assert.deepEqual(out.still_open, ['offered', [false, false]]);
    assert.equal(out.person, 200);
  });
});

describe('The record', () => {
  it('shows amounts only to people who can see the ledger', () => assert.deepEqual(out.amounts, [300, 300, 'hidden']));
  it('shows when the terms were changed or removed', () => {
    assert.deepEqual(out.before, [true, null]);
    assert.deepEqual(out.changed_terms, [false, 5]);
    assert.deepEqual(out.lost_terms, [false, 5]);
    assert.deepEqual(out.put_back, [true, null]);
  });
  it('gives up every copy of a proof link when it is erased', () => assert.deepEqual(out.erased, [false, false]));
});

describe('Editing the details of a Pact', () => {
  it('is over once it is finished, except to put it away', () => assert.deepEqual(out.finished, [[409, 'pact_finished'], [409, 'pact_finished'], 'Bread for books', 'archived']));
  it('is refused when its terms take effect at the same moment', () => {
    assert.equal(lateStatus, '409');
    assert.equal(lateTitle, 'Agreed');
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 40).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
