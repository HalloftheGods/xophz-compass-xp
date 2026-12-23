/**
 * #8096: who may read the CRM list, whose blueprints and realms a caller can reach, and who a new
 * Sprint's Quests may be assigned to. Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/sprint-access-gaps.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}
  $a = $mk( 'a' ); $b = $mk( 'b' ); $admin = $mk( 'admin' );
  ( new WP_User( $admin ) )->set_role( 'administrator' );
  $res   = array();
  $error = function ( $r ) { return array( $r['status'], $r['data']['code'] ?? '' ); };
  $count = function ( $table ) use ( $wpdb, $t ) { return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t[ $table ]}" ); };

  $res['crm_anon']  = $call( 0, 'GET', '/xp/v1/sprints/crm-context' )['status'];
  $res['crm_user']  = $call( $b, 'GET', '/xp/v1/sprints/crm-context' )['status'];
  $res['crm_admin'] = $call( $admin, 'GET', '/xp/v1/sprints/crm-context' )['status'];

  $realm   = $call( $a, 'POST', '/xp/v1/realms', array( 'name' => 'x8096 realm' ) )['data']['id'];
  $private = $call( $a, 'POST', '/xp/v1/sprint-blueprints', array( 'realm_id' => $realm, 'title' => 'x8096 private', 'template' => array( 'quests' => array( array( 'title' => 'secret step' ) ) ) ) )['data']['id'];
  $public  = $call( $a, 'POST', '/xp/v1/sprint-blueprints', array( 'realm_id' => $realm, 'title' => 'x8096 public', 'is_public_marketplace' => true, 'template' => array( 'quests' => array( array( 'title' => 'open step', 'assignee_id' => $a ) ) ) ) )['data']['id'];

  $sees = function ( $as, $realm_id = '' ) use ( $private, $public ) {
    wp_set_current_user( $as );
    $r = new WP_REST_Request( 'GET', '/xp/v1/sprint-blueprints' );
    if ( '' !== $realm_id ) { $r->set_query_params( array( 'realm_id' => $realm_id ) ); }
    $ids = array_column( rest_do_request( $r )->get_data()['blueprints'], 'id' );
    return array( in_array( $private, $ids, true ), in_array( $public, $ids, true ) );
  };
  $res['owner_all']      = $sees( $a );
  $res['owner_realm']    = $sees( $a, $realm );
  $res['stranger_all']   = $sees( $b );
  $res['stranger_realm'] = $sees( $b, $realm );

  $before = array( $count( 'sprints' ), $count( 'blueprints' ) );
  $res['sprint_in_a_realm']       = $error( $call( $b, 'POST', '/xp/v1/sprints', array( 'title' => 'x8096', 'realm_id' => $realm ) ) );
  $res['blueprint_in_a_realm']    = $error( $call( $b, 'POST', '/xp/v1/sprint-blueprints', array( 'title' => 'x8096', 'realm_id' => $realm ) ) );
  $res['sprint_missing_realm']    = $error( $call( $b, 'POST', '/xp/v1/sprints', array( 'title' => 'x8096', 'realm_id' => 'nope' ) ) );
  $res['blueprint_missing_realm'] = $error( $call( $b, 'POST', '/xp/v1/sprint-blueprints', array( 'title' => 'x8096', 'realm_id' => 'nope' ) ) );
  $res['assign_other'] = $error( $call( $b, 'POST', '/xp/v1/sprints', array( 'title' => 'x8096', 'quests' => array( array( 'title' => 'ok' ), array( 'title' => 'q', 'assignee_id' => $a ) ) ) ) );
  $res['rows_added']   = array( $count( 'sprints' ) - $before[0], $count( 'blueprints' ) - $before[1] );

  $make = function ( $as, $body ) use ( $call ) { return $call( $as, 'POST', '/xp/v1/sprints', $body ); };
  $own = $make( $b, array( 'title' => 'x8096 own', 'quests' => array( array( 'title' => 'mine', 'assignee_id' => $b ), array( 'title' => 'default' ) ) ) );
  $res['personal_realm'] = array( $own['status'], ( $own['data']['realm']['owner_id'] ?? 0 ) === $b, array_column( $own['data']['quests'] ?? array(), 'assignee_id' ) === array( $b, $b ) );
  $res['owner_realm_sprint'] = $make( $a, array( 'title' => 'x8096 a', 'realm_id' => $realm ) )['data']['realm_id'] === $realm;

  $stolen = $make( $b, array( 'title' => 'x8096 copy', 'blueprint_id' => $private ) );
  $res['private_blueprint_copy'] = array( $stolen['status'], $stolen['data']['blueprint_id'] ?? null, count( $stolen['data']['quests'] ?? array() ) );
  $shared = $make( $b, array( 'title' => 'x8096 shared', 'blueprint_id' => $public ) );
  $res['public_blueprint_copy'] = array( $shared['status'], ( $shared['data']['blueprint_id'] ?? '' ) === $public, ( $shared['data']['quests'][0]['assignee_id'] ?? 0 ) === $b );
  $res['own_blueprint_copy'] = count( $make( $a, array( 'title' => 'x8096 mine', 'blueprint_id' => $private ) )['data']['quests'] );

  // Include Sprints that should have been refused, so a failing run leaves nothing behind either.
  $sids = $wpdb->get_col( $wpdb->prepare( "SELECT sprint_id FROM {$t['sprint_members']} WHERE user_id IN ( %d, %d )", $a, $b ) );
  $cleanup( array( $a, $b, $admin ), $sids );
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

describe('CRM list access', () => {
  it('is for administrators only', () => {
    assert.strictEqual(out.crm_anon, 401);
    assert.strictEqual(out.crm_user, 403);
    assert.strictEqual(out.crm_admin, 200);
  });
});

describe('Blueprint visibility', () => {
  it('shows an owner their private and public blueprints', () => {
    assert.deepStrictEqual(out.owner_all, [true, true]);
    assert.deepStrictEqual(out.owner_realm, [true, true]);
  });
  it('shows everyone else only the public one, with or without the realm id', () => {
    assert.deepStrictEqual(out.stranger_all, [false, true]);
    assert.deepStrictEqual(out.stranger_realm, [false, true]);
  });
  it("does not copy someone else's private blueprint into a new Sprint", () => {
    assert.deepStrictEqual(out.private_blueprint_copy, [200, null, 0]);
    assert.strictEqual(out.own_blueprint_copy, 1);
  });
});

describe('Realm ownership', () => {
  it("refuses a Sprint or blueprint in another person's realm, or a missing one", () => {
    const refused = [403, 'realm_forbidden'];
    assert.deepStrictEqual(out.sprint_in_a_realm, refused);
    assert.deepStrictEqual(out.blueprint_in_a_realm, refused);
    assert.deepStrictEqual(out.sprint_missing_realm, refused);
    assert.deepStrictEqual(out.blueprint_missing_realm, refused);
  });
  it('uses the personal realm by default and an owned realm on request', () => {
    assert.deepStrictEqual(out.personal_realm, [200, true, true]);
    assert.strictEqual(out.owner_realm_sprint, true);
  });
});

describe('Quests sent with a new Sprint', () => {
  it('can only be assigned to its creator', () => {
    assert.deepStrictEqual(out.assign_other, [400, 'invalid_assignee']);
  });
  it('go to the creator when they come from a blueprint', () => {
    assert.deepStrictEqual(out.public_blueprint_copy, [200, true, true]);
  });
  it('leave no row behind when refused', () => {
    assert.deepStrictEqual(out.rows_added, [0, 0]);
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 4).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
