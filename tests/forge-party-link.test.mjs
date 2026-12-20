/**
 * Forge T1: the six party archetypes and the sprint party_id link. The archetype check runs on the
 * class in a bare PHP process; the sprint link runs against the live local WordPress (wp eval in
 * the u-wordpress container), creating throwaway parties and sprints and deleting them after.
 * Run alone with `node tests/forge-party-link.test.mjs`, or through run-tests.mjs.
 */

import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';

const PLUGIN = '/var/www/html/wp-content/plugins/xophz-compass-xp';

function runBare(code) {
  const res = spawnSync('docker', ['exec', '-i', 'u-wordpress', 'php'], { input: `<?php\n${code}`, encoding: 'utf8', timeout: 15000 });
  if (res.status !== 0) throw new Error(`PHP failed: ${res.stderr || res.stdout}`);
  return JSON.parse(res.stdout.trim());
}

function runWp(code) {
  const res = spawnSync('docker', ['exec', 'u-wordpress', 'wp', '--allow-root', 'eval', code], { encoding: 'utf8', timeout: 60000 });
  if (res.status !== 0) throw new Error(`wp eval failed: ${res.stderr || res.stdout}`);
  const line = res.stdout.split('\n').reverse().find((l) => l.startsWith('JSON:'));
  if (!line) throw new Error(`no JSON line in: ${res.stdout}`);
  return JSON.parse(line.slice(5));
}

describe('Forge archetypes', () => {
  it('accepts the six archetypes and falls back to builder', () => {
    const out = runBare(`
      function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\\-]/', '', strtolower( $k ) ); }
      require_once '${PLUGIN}/includes/parties/class-xophz-compass-xp-party-sessions.php';
      $c = 'Xophz_Compass_Xp_Party_Sessions';
      echo json_encode( array_map( [ $c, 'sanitize_archetype' ], [ 'gaming', 'academic', 'builder', 'organization', 'family', 'company', 'wizard', '' ] ) );`);
    assert.deepStrictEqual(out, ['gaming', 'academic', 'builder', 'organization', 'family', 'company', 'builder', 'builder']);
  });
});

describe('Forge sprint party_id', () => {
  it('stores own party, refuses others, defaults to 0, and echoes int party_id', () => {
    const out = runWp(`
      global $wpdb;
      $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
      $ids = get_users( array( 'fields' => 'ID', 'number' => 2 ) );
      $me = (int) $ids[0]; $other = (int) $ids[1];
      $mk = function ( $author, $status ) { return wp_insert_post( array( 'post_type' => Xophz_Compass_Xp_Parties::CPT, 'post_status' => $status, 'post_title' => 'forge-t1-test', 'post_author' => $author ) ); };
      $mine = $mk( $me, 'publish' ); $theirs = $mk( $other, 'publish' ); $draft = $mk( $me, 'draft' );
      wp_set_current_user( $me );
      $rest = new Xophz_Compass_Xp_Sprints_Rest();
      $call = function ( $params ) use ( $rest ) {
        $r = new WP_REST_Request( 'POST', '/xp/v1/sprints' );
        $r->set_header( 'content-type', 'application/json' );
        $r->set_body( wp_json_encode( $params ) );
        return $rest->rest_create_sprint( $r );
      };
      $res = array();
      $a = $call( array( 'title' => 'T1 own', 'party_id' => $mine ) );
      $res['own'] = $a instanceof WP_REST_Response ? $a->get_data() : array( 'id' => '' );
      $res['own_row'] = $wpdb->get_var( $wpdb->prepare( "SELECT party_id FROM {$t['sprints']} WHERE id = %s", $res['own']['id'] ) );
      $b = $call( array( 'title' => 'T1 other', 'party_id' => $theirs ) );
      $res['other'] = is_wp_error( $b ) ? array( $b->get_error_code(), $b->get_error_data()['status'] ) : 'created';
      $c = $call( array( 'title' => 'T1 draft', 'party_id' => $draft ) );
      $res['draft'] = is_wp_error( $c ) ? $c->get_error_code() : 'created';
      $d = $call( array( 'title' => 'T1 none' ) );
      $res['none'] = $d instanceof WP_REST_Response ? $d->get_data() : array( 'id' => '' );
      $res['count_bad'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['sprints']} WHERE title IN ('T1 other','T1 draft')" );
      foreach ( array( $res['own']['id'], $res['none']['id'] ) as $sid ) {
        $wpdb->delete( $t['quests'], array( 'sprint_id' => $sid ) );
        $wpdb->delete( $t['sprint_members'], array( 'sprint_id' => $sid ) );
        $wpdb->delete( $t['sprints'], array( 'id' => $sid ) );
      }
      foreach ( array( $mine, $theirs, $draft ) as $pid ) { wp_delete_post( $pid, true ); }
      $res['mine'] = $mine;
      echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);
    assert.strictEqual(out.own.party_id, out.mine, 'own party echoed');
    assert.strictEqual(Number(out.own_row), out.mine, 'own party stored');
    assert.deepStrictEqual(out.other, ['xp_forge_party_forbidden', 403]);
    assert.strictEqual(out.draft, 'xp_forge_party_forbidden');
    assert.strictEqual(out.none.party_id, 0);
    assert.strictEqual(out.count_bad, 0, 'no rows for refused links');
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 4).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
