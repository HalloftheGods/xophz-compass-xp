/**
 * Public member handles (#8083): user_nicename is never the email address minus punctuation.
 * Covers detection, new-account handles, REST masking and the repair of existing accounts.
 */

import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, assert } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { runPhpJson, lintPhpFile } from '../../xophz-compass/tests/harness/php-executor.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const CLASS_FILE = path.join(HERE, '../includes/class-xophz-compass-xp-public-handle.php');

const PRELUDE = `
if (!function_exists('sanitize_title')) { function sanitize_title($s) { $s = strtolower($s); $s = str_replace('.', '-', $s); $s = preg_replace('/[^a-z0-9 _-]/', '', $s); return trim(preg_replace('/[\\s-]+/', '-', $s), '-'); } }
if (!function_exists('wp_generate_password')) { function wp_generate_password($n) { return substr(bin2hex(random_bytes($n)), 0, $n); } }
if (!function_exists('get_user_by')) { function get_user_by($f, $v) { return false; } }
if (!function_exists('get_userdata')) { function get_userdata($id) { return (object) ['ID' => $id]; } }
if (!function_exists('update_user_meta')) { function update_user_meta($id, $k, $v) { $GLOBALS['__meta'][$id][$k] = $v; return true; } }
if (!function_exists('clean_user_cache')) { function clean_user_cache($u) { $GLOBALS['__cleaned'][] = $u->ID; } }
class Fake_Response { public $data; function __construct($d) { $this->data = $d; } function get_data() { return $this->data; } function set_data($d) { $this->data = $d; } }
class Fake_Request { public $ctx; function __construct($c) { $this->ctx = $c; } function get_param($k) { return 'context' === $k ? $this->ctx : null; } }
class Fake_Wpdb {
  public $users = 'wp_users'; public $rows; public $updates = [];
  function __construct($rows) { $this->rows = $rows; }
  function get_results($sql) { return $this->rows; }
  function update($t, $d, $w) { $this->updates[] = [$w['ID'], $d['user_nicename']]; return 1; }
}
function u($id, $login, $email, $slug) { return (object) ['ID' => $id, 'user_login' => $login, 'user_email' => $email, 'user_nicename' => $slug]; }
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/class-xophz-compass-xp-public-handle.php';
$H = 'Xophz_Compass_Xp_Public_Handle';
`;

describe('XP public handles (#8083)', () => {
  it('lints', () => {
    lintPhpFile(CLASS_FILE);
  });

  it('detects slugs built from an email login or email, with collision suffixes and the 50 character cut', () => {
    const out = runPhpJson(`${PRELUDE}
      $long = str_repeat('a', 60) . '@example.com';
      echo json_encode( array_map( [ $H, 'is_email_derived' ], [
        u(1, 'pat@example.com', 'pat@example.com', 'patexample-com'),
        u(2, 'pat@example.com', 'new@example.com', 'patexample-com-2'),
        u(3, 'pat', 'pat@example.com', 'patexample-com'),
        u(4, $long, $long, str_repeat('a', 50)),
        u(5, $long, $long, str_repeat('a', 48) . '-2'),
        u(6, 'pat', 'pat@example.com', 'pat'),
        u(7, 'pat@example.com', 'pat@example.com', 'member-1a2b3c4d'),
        u(8, 'pat@example.com', 'pat@example.com', 'patricia'),
        null,
      ] ) );`);
    assert.deepStrictEqual(out, [true, true, true, true, true, false, false, false, false]);
  });

  it('gives a new email-login account a neutral handle and leaves other accounts alone', () => {
    const out = runPhpJson(`${PRELUDE}
      $f = new $H();
      $email = $f->filter_insert_data( [ 'user_nicename' => 'patexample-com', 'user_email' => 'pat@example.com', 'user_login' => 'pat@example.com' ], false, null, [] );
      $update = $f->filter_insert_data( [ 'user_nicename' => 'patexample-com', 'user_email' => 'new@example.com' ], true, 5, [ 'user_login' => 'pat@example.com' ] );
      $plain = $f->filter_insert_data( [ 'user_nicename' => 'pat', 'user_email' => 'pat@example.com', 'user_login' => 'pat' ], false, null, [] );
      echo json_encode( [ $email['user_nicename'], $update['user_nicename'], $plain['user_nicename'] ] );`);
    assert.ok(/^member-[a-z0-9]{8}$/.test(out[0]), out[0]);
    assert.ok(/^member-[a-z0-9]{8}$/.test(out[1]), out[1]);
    assert.strictEqual(out[2], 'pat');
  });

  it('blanks an email-derived slug and link in REST users, except in edit context', () => {
    const out = runPhpJson(`${PRELUDE}
      $f = new $H();
      $bad = u(1, 'pat@example.com', 'pat@example.com', 'patexample-com');
      $data = [ 'id' => 1, 'slug' => 'patexample-com', 'link' => 'https://x.test/author/patexample-com/' ];
      $view = $f->filter_rest_user( new Fake_Response( $data ), $bad, new Fake_Request( 'view' ) );
      $edit = $f->filter_rest_user( new Fake_Response( $data ), $bad, new Fake_Request( 'edit' ) );
      $ok = $f->filter_rest_user( new Fake_Response( [ 'slug' => 'pat' ] ), u(2, 'pat', 'pat@example.com', 'pat'), new Fake_Request( 'view' ) );
      echo json_encode( [ $view->data, $edit->data['slug'], $ok->data['slug'], $H::for_user( $bad ), $H::for_user( u(2, 'pat', 'p@example.com', 'pat') ) ] );`);
    assert.deepStrictEqual(out, [{ id: 1, slug: '', link: '' }, 'patexample-com', 'pat', '', 'pat']);
  });

  it('repairs only affected accounts, writes nothing on a dry run and keeps the old slug', () => {
    const out = runPhpJson(`${PRELUDE}
      $GLOBALS['__meta'] = []; $GLOBALS['__cleaned'] = [];
      $GLOBALS['wpdb'] = new Fake_Wpdb( [ u(1, 'pat@example.com', 'pat@example.com', 'patexample-com'), u(2, 'pat', 'p@example.com', 'pat') ] );
      $dry = $H::repair( false );
      $dry_writes = count( $GLOBALS['wpdb']->updates );
      $done = $H::repair( true );
      echo json_encode( [ $dry, $dry_writes, $done, $GLOBALS['wpdb']->updates, $GLOBALS['__meta'], $GLOBALS['__cleaned'] ] );`);
    assert.deepStrictEqual(out[0], [1]);
    assert.strictEqual(out[1], 0);
    assert.deepStrictEqual(out[2], [1]);
    assert.strictEqual(out[3].length, 1);
    assert.strictEqual(out[3][0][0], 1);
    assert.ok(/^member-[a-z0-9]{8}$/.test(out[3][0][1]));
    assert.deepStrictEqual(out[4], { 1: { _xp_previous_nicename: 'patexample-com' } });
    assert.deepStrictEqual(out[5], [1]);
  });
});
