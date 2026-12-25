/**
 * #8147: running a guild's roster. The leader can change their own role and hand the guild over,
 * Officers can add and remove ordinary members, and the member search covers the whole site.
 * Officer is a power only the leader grants: a role text someone picked for themselves gives none.
 * Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/party-roster.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}
  $lead = $mk( 'lead' ); $mate = $mk( 'mate' ); $two = $mk( 'two' ); $three = $mk( 'three' ); $out = $mk( 'out' );
  $mail = $mk( 'mail' );
  $users = array( $lead, $mate, $two, $three, $out, $mail );
  $pids = array(); $res = array();
  try {
    $pid  = $call( $lead, 'POST', '/xp/v1/parties', array( 'title' => 'x8147', 'archetype' => 'gaming', 'roles' => array( 'Client Contact', 'Officer' ) ) )['data']['id'];
    $pids[] = $pid;
    $base = "/xp/v1/parties/{$pid}";
    $err  = function ( $r ) { return array( $r['status'], $r['data']['code'] ?? '' ); };
    $who  = function ( $id ) use ( $call, $lead, $base ) {
      foreach ( Xophz_Compass_Xp_Parties::serialize_party( get_post( (int) basename( $base ) ), $lead )['members'] as $m ) {
        if ( $m['user_id'] === $id ) { return array( $m['role'], $m['is_officer'] ); }
      }
      return null;
    };
    $role = function ( $as, $id, $role ) use ( $call, $base ) { return $call( $as, 'POST', "{$base}/members/{$id}/role", array( 'role' => $role ) ); };
    $add  = function ( $as, $id, $role = 'Member' ) use ( $call, $base ) { return $call( $as, 'POST', "{$base}/members", array( 'user_id' => $id, 'role' => $role ) ); };
    $kick = function ( $as, $id ) use ( $call, $base ) { return $call( $as, 'POST', "{$base}/members/{$id}/remove" ); };
    $code = function () use ( $pid ) { return get_post_meta( $pid, Xophz_Compass_Xp_Party_Sessions::META_INVITE_CODE, true ); };

    // The leader's own role.
    $res['own'] = array( $role( $lead, $lead, 'Client Contact' )['status'], $who( $lead ), $err( $role( $lead, $lead, 'Officer' ) ) );

    // A self-chosen "Officer" is worth nothing, by either way in.
    $call( $mate, 'POST', "{$base}/join", array( 'role' => 'Officer' ) );
    $call( $two, 'POST', '/xp/v1/parties/join-code', array( 'code' => $code(), 'role' => ' guild LEADER ' ) );
    $res['self_made'] = array( $who( $mate ), $who( $two ), $err( $add( $mate, $out ) ), $err( $kick( $mate, $two ) ) );
    $rows = get_post_meta( $pid, Xophz_Compass_Xp_Parties::META_MEMBERS, true );
    $rows[1]['role'] = 'Officer';
    update_post_meta( $pid, Xophz_Compass_Xp_Parties::META_MEMBERS, $rows );
    $res['old_label'] = array( $who( $mate ), $err( $add( $mate, $out ) ) );

    // Granted by the leader.
    $res['grant']  = array( $role( $lead, $mate, 'Officer' )['status'], $who( $mate ) );
    $res['crown']  = $err( $role( $lead, $mate, 'Guild Leader' ) );
    $res['absent'] = $err( $role( $lead, $out, 'Member' ) );
    $res['officer_adds'] = array( $add( $mate, $three, 'Client Contact' )['status'], $who( $three ) );
    $res['officer_limits'] = array(
      'grants'   => $err( $add( $mate, $out, 'officer' ) ),
      'roles'    => $err( $role( $mate, $three, 'Member' ) ),
      'self'     => $err( $role( $mate, $mate, 'Member' ) ),
      'settings' => $err( $call( $mate, 'POST', $base, array( 'title' => 'Mine' ) ) ),
      'leader'   => $err( $kick( $mate, $lead ) ),
      'handover' => $err( $call( $mate, 'POST', "{$base}/leader", array( 'user_id' => $mate ) ) ),
    );
    $role( $lead, $two, 'Officer' );
    $res['officer_vs_officer'] = array( $err( $kick( $mate, $two ) ), $kick( $lead, $two )['status'] );
    $was = $code();
    $res['officer_removes'] = array( $kick( $mate, $three )['status'], $who( $three ), $code() !== $was );
    $role( $lead, $mate, 'Member' );
    $res['taken_back'] = array( $who( $mate ), $err( $add( $mate, $three ) ) );

    // Search.
    wp_update_user( array( 'ID' => $three, 'display_name' => 'Zebulon Quillfeather' ) );
    $wpdb->update( $wpdb->users, array( 'display_name' => 'quillfeather@secret-mail.test', 'user_login' => 'quillfeather@secret-mail.test' ), array( 'ID' => $mail ) );
    update_user_meta( $mail, 'nickname', 'Nicky Birch' ); clean_user_cache( $mail );
    $find = function ( $as, $text ) use ( $call, $base ) {
      wp_set_current_user( $as );
      $r = new WP_REST_Request( 'GET', "{$base}/candidates" ); $r->set_param( 'search', $text );
      $r = rest_do_request( $r ); $d = $r->get_data();
      return 200 === $r->get_status() ? array_map( function ( $c ) { return array( $c['user_id'], $c['display_name'] ); }, $d['candidates'] ) : array( $r->get_status(), $d['code'] );
    };
    $res['search'] = array(
      'name'    => $find( $lead, 'quillfea' ), 'nick' => $find( $lead, 'nicky' ), 'email' => $find( $lead, 'secret-mail' ),
      'present' => $find( $lead, get_userdata( $mate )->user_login ), 'none' => $find( $lead, 'no-such-person-zz' ),
      'member'  => $find( $mate, 'quill' ), 'outsider' => $find( $out, 'quill' ), 'visitor' => $find( 0, 'quill' ),
    );
    $all = array_map( function ( $c ) { return $c[0]; }, $find( $lead, '' ) );
    $res['search_blank'] = array( count( $all ) > 0, count( $all ) <= 20, in_array( $lead, $all, true ) );

    // Handover.
    $hand = function ( $as, $id ) use ( $call, $base ) { return $call( $as, 'POST', "{$base}/leader", array( 'user_id' => $id ) ); };
    $res['stuck'] = $err( $call( $lead, 'POST', "{$base}/leave" ) );
    $res['hand_bad'] = array( $err( $hand( $lead, $out ) ), $err( $hand( $lead, $lead ) ), $err( $hand( $out, $out ) ) );
    update_post_meta( $pid, Xophz_Compass_Xp_Parties::META_MILESTONES, array( array( 'id' => 'ms_old', 'title' => 'Old', 'tier' => 'small', 'completed' => false ) ) );
    $role( $lead, $lead, 'Guild Leader' ); $role( $lead, $mate, 'Officer' );
    $r = $hand( $lead, $mate );
    $res['hand'] = array( $r['status'], $r['data']['leader_id'] === $mate, $r['data']['title'], $who( $mate ), $who( $lead ) );
    $res['old_goal'] = get_post_meta( $pid, Xophz_Compass_Xp_Parties::META_MILESTONES, true )[0]['added_by'] === $lead;
    $res['after'] = array( $err( $add( $lead, $out ) ), $err( $hand( $lead, $lead ) ), $add( $mate, $out )['status'], $call( $lead, 'POST', "{$base}/leave" )['status'] );
  } finally {
    $cleanup( $users, array(), $pids );
  }
  echo "\\nJSON:" . wp_json_encode( $res + array( 'ids' => compact( 'lead', 'mate', 'two', 'three', 'out', 'mail' ) ) ) . "\\n";
`);

const same = (actual, expected) => assert.deepEqual(actual, expected);

describe('Guild roster (#8147)', () => {
  it('lets the leader change their own role, but not to Officer', () => {
    same(out.own, [200, ['Client Contact', false], [400, 'invalid_role']]);
  });

  it('gives nothing for a role someone picked themselves', () => {
    const plain = ['Member', false];
    same(out.self_made, [plain, plain, [403, 'forbidden'], [403, 'forbidden']]);
    same(out.old_label, [plain, [403, 'forbidden']]);
  });

  it('lets the leader make an Officer, but only a handover makes a leader', () => {
    same(out.grant, [200, ['Officer', true]]);
    same(out.crown, [400, 'invalid_role']);
    same(out.absent, [404, 'member_not_found']);
  });

  it('lets an Officer add and remove ordinary members and nothing more', () => {
    same(out.officer_adds, [200, ['Client Contact', false]]);
    same(out.officer_removes, [200, null, true]);
    same(out.officer_limits, {
      grants: [403, 'forbidden'], roles: [403, 'forbidden'], self: [403, 'forbidden'],
      settings: [403, 'forbidden'], leader: [400, 'cannot_remove_leader'], handover: [403, 'forbidden'],
    });
    same(out.officer_vs_officer, [[403, 'forbidden'], 200]);
    same(out.taken_back, [['Member', false], [403, 'forbidden']]);
  });

  it('finds any member by the name others see, and never by email', () => {
    const { three, mail } = out.ids;
    same(out.search.name, [[three, 'Zebulon Quillfeather']]);
    same(out.search.nick, [[mail, 'Nicky Birch']]);
    same(out.search.email, []);
    same(out.search.present, []);
    same(out.search.none, []);
    same(out.search_blank, [true, true, false]);
  });

  it('answers the search only for people who can add members', () => {
    same(out.search.member, [403, 'forbidden']);
    same(out.search.outsider, [403, 'forbidden']);
    same(out.search.visitor[0], 401);
  });

  it('hands the guild to another member and drops the old leader to a plain one', () => {
    same(out.stuck, [400, 'leader_cannot_leave']);
    same(out.hand_bad, [[404, 'member_not_found'], [400, 'already_leader'], [403, 'forbidden']]);
    same(out.hand, [200, true, 'x8147', ['Guild Leader', false], ['Member', false]]);
    same(out.after, [[403, 'forbidden'], [403, 'forbidden'], 200, 200]);
  });

  it("keeps the old leader as the author of milestones made before authors were stored", () => {
    same(out.old_goal, true);
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 30).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
