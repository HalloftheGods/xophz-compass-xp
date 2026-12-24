/**
 * Shared helper for tests that run against the live local WordPress (`wp eval` in the u-wordpress
 * container). Go through `$call` so route registration and permission callbacks are exercised too.
 *
 *   const out = runWp(`${PHP_HELPERS}
 *     $lead = $mk( 'lead' );
 *     $res  = $call( $lead, 'GET', '/xp/v1/sprints' );
 *     $cleanup( array( $lead ) );
 *     echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);
 */

import { spawnSync } from 'node:child_process';

/** Run PHP inside WordPress and return the value it printed on its last `JSON:` line. */
export function runWp(code) {
  const res = spawnSync('docker', ['exec', 'u-wordpress', 'wp', '--allow-root', 'eval', code], { encoding: 'utf8', timeout: 300000 });
  if (res.status !== 0) throw new Error(`wp eval failed (${res.error?.code ?? res.status}): ${res.stderr}\n${res.stdout}`);
  const line = res.stdout.split('\n').reverse().find((l) => l.startsWith('JSON:'));
  if (!line) throw new Error(`no JSON line in: ${res.stdout}`);
  return JSON.parse(line.slice(5));
}

/**
 * PHP to put at the top of a runWp script. Sets `$t` (Sprint table names) and defines:
 *   $mk( $name )                                     a throwaway subscriber's id
 *   $call( $as, $method, $path, $body = null )       array( status, data ) from rest_do_request
 *   $cleanup( $user_ids, $sprint_ids, $party_ids )   removes them and the rows that hang off them
 */
export const PHP_HELPERS = `
  global $wpdb;
  $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
  Xophz_Compass_Xp_Sprints_Schema::install();
  Xophz_Compass_Xp_Pacts_Schema::install();
  $mk = function ( $name ) {
    $id = wp_insert_user( array( 'user_login' => 'xptest_' . $name . '_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
    if ( is_wp_error( $id ) ) { throw new Exception( $id->get_error_message() ); }
    return (int) $id;
  };
  $call = function ( $as, $method, $path, $body = null ) {
    wp_set_current_user( $as );
    $r = new WP_REST_Request( $method, $path );
    if ( null !== $body ) { $r->set_header( 'content-type', 'application/json' ); $r->set_body( wp_json_encode( $body ) ); }
    $res = rest_do_request( $r );
    return array( 'status' => $res->get_status(), 'data' => $res->get_data() );
  };
  $cleanup = function ( $user_ids, $sprint_ids = array(), $party_ids = array() ) use ( $wpdb, $t ) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_set_current_user( 0 ); // WPMU DEV Dashboard refuses to delete the admin who is signed in.
    foreach ( $sprint_ids as $sid ) {
      foreach ( array( 'sprint_invites', 'quests', 'sprint_ledger', 'sprint_checkins', 'sprint_members' ) as $table ) {
        $wpdb->delete( $t[ $table ], array( 'sprint_id' => $sid ) );
      }
      foreach ( Xophz_Compass_Xp_Pacts_Schema::table_names() as $table ) { $wpdb->delete( $table, array( 'sprint_id' => $sid ) ); }
      $wpdb->delete( $t['sprints'], array( 'id' => $sid ) );
    }
    foreach ( $party_ids as $pid ) { wp_delete_post( $pid, true ); }
    foreach ( $user_ids as $uid ) {
      foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t['realms']} WHERE owner_id = %d", $uid ) ) as $rid ) {
        $wpdb->delete( $t['blueprints'], array( 'realm_id' => $rid ) );
      }
      $wpdb->delete( $t['realms'], array( 'owner_id' => $uid ) );
      $wpdb->delete( Xophz_Compass_Xp_Ledger::table_name(), array( 'user_id' => $uid ) );
      wp_delete_user( $uid );
    }
  };
`;

/** PHP defining $terms( $over ): complete two-seat terms, with top-level keys replaced by $over. */
export const PACT_HELPERS = `
  $terms = function ( $over = array() ) {
    return array_merge( array(
      'title'    => 'Bread for books',
      'summary'  => 'Say it, 😀 誓い.',
      'seats'    => array( array( 'id' => 's1', 'label' => 'Maker' ), array( 'id' => 's2', 'label' => 'Client' ) ),
      'promises' => array( array( 'id' => 'p1', 'by' => 's1', 'to' => 's2', 'what' => 'Bake a loaf', 'due' => null, 'size' => 'medium', 'value_cents' => 0 ) ),
      'money'    => array( 'billing_type' => 'none', 'budget_cents' => 0, 'deposit_percent' => 0 ),
      'ending'   => 'When the loaf is eaten.',
    ), $over );
  };
`;

/**
 * PHP for tests of a sealed Pact, after PACT_HELPERS and with $as_lead set. $table( $lead, $client )
 * makes a Pact with the lead as Maker (s1) and the client in s2, offered; $agree also seals it.
 */
export const PACT_TABLE = `
  $err  = function ( $r ) { return array( $r['status'], $r['data']['code'] ?? '' ); };
  $post = function ( $as, $sid, $path, $body = array() ) use ( $call ) { return $call( $as, 'POST', "/xp/v1/sprints/{$sid}{$path}", $body ); };
  $get  = function ( $as, $sid, $path = '' ) use ( $call ) { return $call( $as, 'GET', "/xp/v1/sprints/{$sid}{$path}" ); };
  $sit  = function ( $sid, $lead, $user, $seat, $role = 'client_guest' ) use ( $call, $post ) {
    $token = $post( $lead, $sid, '/invites', array( 'role' => $role, 'seat_id' => $seat ) )['data']['token'];
    return $call( $user, 'POST', "/xp/v1/invites/{$token}/redeem" )['status'];
  };
  $table = function ( $lead, $client, $over = array() ) use ( $call, $post, $sit, $terms ) {
    $sid = $call( $lead, 'POST', '/xp/v1/sprints', array( 'kit' => 'handshake', 'terms' => $terms( $over ) ) )['data']['id'];
    $sit( $sid, $lead, $client, 's2' );
    $post( $lead, $sid, '/terms/offer' );
    return $sid;
  };
  $seal = function ( $as, $sid, $over = array() ) use ( $get, $post, $as_lead ) {
    $open = $get( $as_lead ?: $as, $sid, '/terms' )['data']['open'] ?? array( 'version' => 1, 'fingerprint' => '' );
    return $post( $as, $sid, '/seal', $over + array( 'version' => $open['version'], 'fingerprint' => $open['fingerprint'], 'typed_name' => 'Name Typed' ) );
  };
  $types = function ( $as, $sid ) use ( $get ) { return array_reverse( wp_list_pluck( $get( $as, $sid, '/chronicle' )['data']['events'], 'type' ) ); };
  $agree = function ( $lead, $client, $over = array() ) use ( $table, $seal ) {
    $sid = $table( $lead, $client, $over );
    foreach ( array( $lead, $client ) as $who ) { $seal( $who, $sid ); }
    return $sid;
  };
`;
