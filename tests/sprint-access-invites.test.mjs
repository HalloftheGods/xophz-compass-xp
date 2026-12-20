/**
 * #8055: Sprint isolation and role-scoped Summon invites. Runs against the live local WordPress
 * (wp eval in the u-wordpress container) through rest_do_request, so route registration and
 * permission callbacks are exercised too. Creates throwaway users and a Sprint, deletes them after.
 * Run alone with `node tests/sprint-access-invites.test.mjs`, or through run-tests.mjs.
 */

import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';

function runWp(code) {
  const res = spawnSync('docker', ['exec', 'u-wordpress', 'wp', '--allow-root', 'eval', code], { encoding: 'utf8', timeout: 90000 });
  if (res.status !== 0) throw new Error(`wp eval failed: ${res.stderr || res.stdout}`);
  const line = res.stdout.split('\n').reverse().find((l) => l.startsWith('JSON:'));
  if (!line) throw new Error(`no JSON line in: ${res.stdout}`);
  return JSON.parse(line.slice(5));
}

const out = runWp(`
  global $wpdb;
  $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
  Xophz_Compass_Xp_Sprints_Schema::install();
  $mk = function ( $n ) { return wp_insert_user( array( 'user_login' => 'x8055_' . $n . '_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) ); };
  $lead = $mk( 'lead' ); $out = $mk( 'out' ); $guest = $mk( 'guest' ); $late = $mk( 'late' ); $legacy = $mk( 'legacy' );
  $call = function ( $as, $method, $path, $body = null ) {
    wp_set_current_user( $as );
    $r = new WP_REST_Request( $method, $path );
    if ( null !== $body ) { $r->set_header( 'content-type', 'application/json' ); $r->set_body( wp_json_encode( $body ) ); }
    $res = rest_do_request( $r );
    return array( 'status' => $res->get_status(), 'data' => $res->get_data() );
  };
  $res = array();

  $s = $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8055 sprint', 'quests' => array( array( 'title' => 'q1' ) ) ) );
  $sid = $s['data']['id']; $qid = $s['data']['quests'][0]['id']; $code = $s['data']['invite_code'];
  $res['lead_sees_code'] = $code !== '';

  $res['out_get'] = $call( $out, 'GET', "/xp/v1/sprints/$sid" )['status'];
  $res['out_list_count'] = count( array_filter( $call( $out, 'GET', '/xp/v1/sprints' )['data']['sprints'], function ( $x ) use ( $sid ) { return $x['id'] === $sid; } ) );
  $res['out_add_self_lead'] = $call( $out, 'POST', "/xp/v1/sprints/$sid/members", array( 'user_id' => $out, 'role' => 'lead' ) )['status'];
  $res['out_verify'] = $call( $out, 'POST', "/xp/v1/sprints/$sid/quests/$qid/verify" )['status'];
  $res['out_update'] = $call( $out, 'POST', "/xp/v1/sprints/$sid", array( 'title' => 'pwned' ) )['status'];
  $res['out_invite'] = $call( $out, 'POST', "/xp/v1/sprints/$sid/invites", array( 'role' => 'lead' ) )['status'];

  $j = $call( $legacy, 'POST', "/xp/v1/sprints/summon/$code", array( 'role' => 'lead' ) );
  $res['legacy_role'] = $j['data']['viewer_role'];
  $res['member_sees_code'] = $j['data']['invite_code'];
  $res['member_verify_others'] = $call( $legacy, 'POST', "/xp/v1/sprints/$sid/quests/$qid/verify" )['status'];
  $res['member_update'] = $call( $legacy, 'POST', "/xp/v1/sprints/$sid", array( 'title' => 'nope' ) )['status'];

  $inv = $call( $lead, 'POST', "/xp/v1/sprints/$sid/invites", array( 'role' => 'client_guest', 'max_uses' => 1 ) );
  $tok = $inv['data']['token'];
  $res['token_len'] = strlen( $tok );
  wp_set_current_user( 0 );
  $pv = rest_do_request( new WP_REST_Request( 'GET', "/xp/v1/invites/$tok" ) );
  $res['preview'] = array( $pv->get_status(), $pv->get_data()['sprint_title'] ?? '', $pv->get_data()['role'] ?? '' );
  $res['anon_redeem'] = rest_do_request( new WP_REST_Request( 'POST', "/xp/v1/invites/$tok/redeem" ) )->get_status();

  $g = $call( $guest, 'POST', "/xp/v1/invites/$tok/redeem", array( 'role' => 'lead' ) );
  $res['guest_role'] = array( $g['status'], $g['data']['viewer_role'] ?? '' );
  $res['guest_again'] = $call( $guest, 'POST', "/xp/v1/invites/$tok/redeem" )['status'];
  $l = $call( $late, 'POST', "/xp/v1/sprints/summon/$tok" );
  $res['late'] = array( $l['status'], $l['data']['code'] ?? '' );
  $res['guest_add_quest'] = $call( $guest, 'POST', "/xp/v1/sprints/$sid/quests", array( 'title' => 'q2' ) )['status'];
  $res['lead_assign_outsider'] = $call( $lead, 'POST', "/xp/v1/sprints/$sid/quests", array( 'title' => 'q3', 'assignee_id' => $out ) )['status'];
  $res['uses'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT uses FROM {$t['sprint_invites']} WHERE token = %s", $tok ) );

  $inv2 = $call( $lead, 'POST', "/xp/v1/sprints/$sid/invites", array( 'role' => 'member', 'max_uses' => 0 ) );
  $tok2 = $inv2['data']['token'];
  $res['active_count'] = count( $call( $lead, 'GET', "/xp/v1/sprints/$sid/invites" )['data']['invites'] );
  $res['revoke'] = $call( $lead, 'POST', "/xp/v1/sprints/$sid/invites/$tok2/revoke" )['status'];
  $res['after_revoke'] = $call( $out, 'POST', "/xp/v1/invites/$tok2/redeem" )['data']['code'] ?? '';

  $wpdb->delete( $t['sprint_invites'], array( 'sprint_id' => $sid ) );
  $wpdb->delete( $t['quests'], array( 'sprint_id' => $sid ) );
  $wpdb->delete( $t['sprint_members'], array( 'sprint_id' => $sid ) );
  $wpdb->delete( $t['sprints'], array( 'id' => $sid ) );
  require_once ABSPATH . 'wp-admin/includes/user.php';
  foreach ( array( $lead, $out, $guest, $late, $legacy ) as $u ) {
    $wpdb->delete( $t['realms'], array( 'owner_id' => $u ) );
    wp_delete_user( $u );
  }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

describe('Sprint isolation', () => {
  it('hides a Sprint from people outside it', () => {
    assert.strictEqual(out.out_get, 404);
    assert.strictEqual(out.out_list_count, 0);
  });
  it('refuses outsiders writing to it', () => {
    assert.strictEqual(out.out_add_self_lead, 404);
    assert.strictEqual(out.out_verify, 404);
    assert.strictEqual(out.out_update, 404);
    assert.strictEqual(out.out_invite, 404);
  });
  it('gates writes by role', () => {
    assert.strictEqual(out.member_verify_others, 403, 'member cannot verify a quest assigned to someone else');
    assert.strictEqual(out.member_update, 403);
    assert.strictEqual(out.guest_add_quest, 403, 'client guest cannot add quests');
    assert.strictEqual(out.lead_assign_outsider, 400, 'assignee must be on the roster');
  });
  it('shows the legacy invite code to leads only', () => {
    assert.strictEqual(out.lead_sees_code, true);
    assert.strictEqual(out.member_sees_code, '');
  });
});

describe('Summon invites', () => {
  it('legacy code ignores a requested role and grants member', () => {
    assert.strictEqual(out.legacy_role, 'member');
  });
  it('previews without sign-in and needs sign-in to redeem', () => {
    assert.strictEqual(out.token_len, 32);
    assert.deepStrictEqual(out.preview, [200, 'x8055 sprint', 'client_guest']);
    assert.strictEqual(out.anon_redeem, 401);
  });
  it('grants the token role, not the requested one, and honours single use', () => {
    assert.deepStrictEqual(out.guest_role, [200, 'client_guest']);
    assert.strictEqual(out.guest_again, 200, 'redeeming again as a member is a no-op');
    assert.deepStrictEqual(out.late, [410, 'invite_used_up'], 'summon route also takes tokens');
    assert.strictEqual(out.uses, 1);
  });
  it('lists active invites and refuses revoked ones', () => {
    assert.strictEqual(out.active_count, 1, 'used-up invite is no longer active');
    assert.strictEqual(out.revoke, 200);
    assert.strictEqual(out.after_revoke, 'invite_revoked');
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 4).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
