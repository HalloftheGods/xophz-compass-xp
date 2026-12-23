/**
 * #8099: a Sprint's money entries wait for the other side to confirm them before they count.
 * Runs against the live local WordPress; see lib/wp-live.mjs.
 * Run alone with `node tests/ledger-confirmation.test.mjs`, or through run-tests.mjs.
 */

import { fileURLToPath } from 'node:url';
import { describe, it, assert, harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { PHP_HELPERS, runWp } from './lib/wp-live.mjs';

const out = runWp(`${PHP_HELPERS}
  $lead = $mk( 'lead' ); $client = $mk( 'client' ); $mate = $mk( 'mate' ); $out = $mk( 'out' );
  $res  = array();
  try {
    $new = function () use ( $call, $lead ) { return $call( $lead, 'POST', '/xp/v1/sprints', array( 'title' => 'x8099', 'budget_cents' => 100000 ) )['data']['id']; };
    $add = function ( $as, $sid, $body ) use ( $call ) { return $call( $as, 'POST', "/xp/v1/sprints/{$sid}/ledger", $body + array( 'description' => 'x8099', 'status' => 'paid' ) ); };
    $confirm = function ( $as, $sid, $eid ) use ( $call ) { return $call( $as, 'POST', "/xp/v1/sprints/{$sid}/ledger/{$eid}/confirm" ); };
    $join = function ( $sid, $user, $role ) use ( $call, $lead ) { return $call( $lead, 'POST', "/xp/v1/sprints/{$sid}/members", array( 'user_id' => $user, 'role' => $role ) )['data']; };
    $err  = function ( $r ) { return array( $r['status'], $r['data']['code'] ?? '' ); };
    $sums = function ( $d ) { $s = $d['ledger_summary']; return array( $s['gross_revenue_cents'], $s['total_expenses_cents'], $s['party_payouts_cents'], $s['unconfirmed_cents'] ?? null ); };
    $entry = function ( $d, $amount ) { foreach ( $d['ledger'] as $e ) { if ( $e['amount_cents'] === $amount ) { return $e; } } return array(); };
    $state = function ( $e ) { return array( $e['confirmation'] ?? null, $e['confirmed_by'] ?? null, $e['can_confirm'] ?? null ); };

    // Nobody else can see the ledger yet; a member on the roster cannot, so they do not count.
    $sid = $new();
    $join( $sid, $mate, 'member' );
    $d = $add( $lead, $sid, array( 'entry_type' => 'expense', 'amount_cents' => 2000 ) )['data'];
    $res['alone'] = array( $state( $entry( $d, 2000 ) ), $sums( $d ) );
    $d = $join( $sid, $client, 'client_guest' );
    $res['alone_later'] = array( $state( $entry( $d, 2000 ) ), $sums( $d ), $err( $confirm( $client, $sid, $entry( $d, 2000 )['id'] ?? 'x' ) ) );

    // The client logs a payment; the lead confirms it.
    $r = $add( $client, $sid, array( 'entry_type' => 'client_payment', 'amount_cents' => 50000, 'stripe_payment_id' => 'pi_made_up' ) );
    $e = $entry( $r['data'], 50000 );
    $eid = $e['id'];
    $res['logged']         = array( $r['status'], $state( $e ), $sums( $r['data'] ), $r['data']['ledger_summary']['funded_percent'] );
    $res['author']         = array( ( $e['created_by'] ?? 0 ) === $client, ( $e['author'] ?? '' ) === Xophz_Compass_Xp_Public_Name::for_user( get_userdata( $client ) ) );
    $res['stripe']         = $e['stripe_payment_id'];
    $res['lead_can']       = $entry( $call( $lead, 'GET', "/xp/v1/sprints/{$sid}" )['data'], 50000 )['can_confirm'] ?? null;
    $res['own']            = $err( $confirm( $client, $sid, $eid ) );
    $res['member_confirm'] = $err( $confirm( $mate, $sid, $eid ) );
    $res['stranger']       = array( $add( $out, $sid, array( 'amount_cents' => 1 ) )['status'], $confirm( $out, $sid, $eid )['status'] );
    $other = $new();
    $res['other_sprint']   = array( $err( $confirm( $lead, $other, $eid ) ), $err( $confirm( $lead, $sid, 'nope' ) ) );
    $r = $confirm( $lead, $sid, $eid );
    $e = $entry( $r['data'], 50000 );
    $res['confirmed']      = array( $r['status'], $e['confirmation'] ?? null, ( $e['confirmed_by'] ?? 0 ) === $lead, $e['can_confirm'] ?? null, $sums( $r['data'] ), $r['data']['ledger_summary']['funded_percent'] ?? null );
    $res['confirm_twice']  = $err( $confirm( $lead, $sid, $eid ) );

    // Who may add what, and the lead's own entries waiting for the client.
    $res['client_types'] = array();
    foreach ( array( 'expense', 'party_payout', 'made_up', null ) as $type ) {
      $res['client_types'][] = $err( $add( $client, $sid, array( 'amount_cents' => 7 ) + ( $type ? array( 'entry_type' => $type ) : array() ) ) );
    }
    $res['member_add'] = $err( $add( $mate, $sid, array( 'entry_type' => 'client_payment', 'amount_cents' => 7 ) ) );
    $d = $add( $lead, $sid, array( 'entry_type' => 'party_payout', 'amount_cents' => 300 ) )['data'];
    $res['lead_waits'] = array( $state( $entry( $d, 300 ) ), $sums( $d ) );
    $res['client_confirms'] = $sums( $confirm( $client, $sid, $entry( $d, 300 )['id'] ?? 'x' )['data'] + array( 'ledger_summary' => array( 'gross_revenue_cents' => 0, 'total_expenses_cents' => 0, 'party_payouts_cents' => 0 ) ) );

    // A realm owner who left the roster can still see the ledger.
    $wpdb->delete( $t['sprint_members'], array( 'sprint_id' => $other, 'user_id' => $lead ) );
    $wpdb->insert( $t['sprint_members'], array( 'sprint_id' => $other, 'user_id' => $mate, 'role' => 'lead' ) );
    $d = $add( $mate, $other, array( 'entry_type' => 'expense', 'amount_cents' => 40 ) )['data'];
    $res['realm_owner'] = array( $entry( $d, 40 )['confirmation'] ?? null, $confirm( $lead, $other, $entry( $d, 40 )['id'] ?? 'x' )['status'] );

    // A row from before confirmations.
    $third = $new();
    $wpdb->insert( $t['sprint_ledger'], array( 'id' => Xophz_Compass_Xp_Sprints_Store::uuid(), 'sprint_id' => $third, 'entry_type' => 'client_payment', 'description' => 'old', 'amount_cents' => 900, 'status' => 'paid' ) );
    $d = $call( $lead, 'GET', "/xp/v1/sprints/{$third}" )['data'];
    $e = $entry( $d, 900 );
    $res['legacy'] = array( $state( $e ), $e['author'] ?? null, $sums( $d ), $err( $confirm( $lead, $third, $e['id'] ) ) );
    $res['no_key'] = Xophz_Compass_Xp_Sprints_Store::compute_ledger_summary( array( array( 'amount_cents' => 5, 'entry_type' => 'expense' ) ), 0 )['total_expenses_cents'];
  } finally {
    $sids = $wpdb->get_col( $wpdb->prepare( "SELECT s.id FROM {$t['sprints']} s JOIN {$t['realms']} r ON r.id = s.realm_id WHERE r.owner_id = %d", $lead ) );
    $cleanup( array( $lead, $client, $mate, $out ), $sids );
  }
  echo "\\nJSON:" . wp_json_encode( $res ) . "\\n";`);

// Totals below are [gross revenue, expenses, party payouts, unconfirmed], in cents.
const TYPE_REFUSED = [403, 'entry_type_forbidden'];

describe('An entry the other side can see', () => {
  it('waits, and is left out of the totals', () => {
    assert.deepStrictEqual(out.logged, [200, ['awaiting', 0, false], [0, 2000, 0, 50000], 0]);
    assert.deepStrictEqual(out.lead_waits, [['awaiting', 0, false], [50000, 2000, 0, 300]]);
  });
  it('names who made it and ignores a payment id from the request', () => {
    assert.deepStrictEqual(out.author, [true, true]);
    assert.strictEqual(out.stripe, null);
  });
  it('counts once the other side confirms', () => {
    assert.strictEqual(out.lead_can, true);
    assert.deepStrictEqual(out.confirmed, [200, 'confirmed', true, false, [50000, 2000, 0, 0], 50]);
    assert.deepStrictEqual(out.client_confirms, [50000, 2000, 300, 0]);
  });
  it('waits for a Realm owner who is not on the roster', () => {
    assert.deepStrictEqual(out.realm_owner, ['awaiting', 200]);
  });
});

describe('Confirming', () => {
  it('is refused to whoever made the entry, members and strangers', () => {
    assert.deepStrictEqual(out.own, [403, 'own_entry']);
    assert.deepStrictEqual(out.member_confirm, [403, 'forbidden']);
    assert.deepStrictEqual(out.stranger, [404, 404]);
  });
  it('happens once', () => {
    assert.deepStrictEqual(out.confirm_twice, [409, 'not_awaiting']);
  });
  it("cannot reach another Sprint's entry", () => {
    assert.deepStrictEqual(out.other_sprint, [[404, 'entry_not_found'], [404, 'entry_not_found']]);
  });
});

describe('Adding entries', () => {
  it('lets a client add payments only, and a member nothing', () => {
    assert.deepStrictEqual(out.client_types, [TYPE_REFUSED, TYPE_REFUSED, TYPE_REFUSED, TYPE_REFUSED]);
    assert.deepStrictEqual(out.member_add, [403, 'forbidden']);
  });
});

describe('Entries nobody else could confirm', () => {
  it('count at once, and stay that way when a client joins', () => {
    assert.deepStrictEqual(out.alone, [['one_sided', 0, false], [0, 2000, 0, 0]]);
    assert.deepStrictEqual(out.alone_later, [['one_sided', 0, false], [0, 2000, 0, 0], [409, 'not_awaiting']]);
  });
  it('from before confirmations still count', () => {
    assert.deepStrictEqual(out.legacy, [['legacy', 0, false], '', [900, 0, 0, 0], [409, 'not_awaiting']]);
    assert.strictEqual(out.no_key, 5);
  });
});

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const results = await harness.run();
  for (const f of results.failures) console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 30).join('\n')}`);
  console.log(`${results.passed} passed, ${results.failed} failed`);
  process.exit(results.failed > 0 ? 1 : 0);
}
