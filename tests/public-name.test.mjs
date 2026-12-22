/**
 * Public member names (#8078): an email address is never sent out as a member's name.
 * Covers the fallback order (display_name, nickname, user_login, "Member") and the REST
 * filters that rewrite wp/v2/users `name` and wp/v2/comments `author_name`.
 */

import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, assert } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { runPhpJson, lintPhpFile } from '../../xophz-compass/tests/harness/php-executor.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const CLASS_FILE = path.join(HERE, '../includes/class-xophz-compass-xp-public-name.php');

const PRELUDE = `
$GLOBALS['__meta'] = [];
$GLOBALS['__users'] = [];
if (!function_exists('get_user_meta')) { function get_user_meta($id, $key, $single = false) { return $GLOBALS['__meta'][$id][$key] ?? ''; } }
if (!function_exists('get_userdata')) { function get_userdata($id) { return $GLOBALS['__users'][$id] ?? false; } }
class Fake_Response { public $data; function __construct($d) { $this->data = $d; } function get_data() { return $this->data; } function set_data($d) { $this->data = $d; } }
class Fake_Request { public $ctx; function __construct($c) { $this->ctx = $c; } function get_param($k) { return 'context' === $k ? $this->ctx : null; } }
require_once '/var/www/html/wp-content/plugins/xophz-compass-xp/includes/class-xophz-compass-xp-public-name.php';
$N = 'Xophz_Compass_Xp_Public_Name';
`;

function user(id, display_name, user_login) {
  return `(object) [ 'ID' => ${id}, 'display_name' => ${JSON.stringify(display_name)}, 'user_login' => ${JSON.stringify(user_login)} ]`;
}

describe('XP public names (#8078)', () => {
  it('lints', () => {
    lintPhpFile(CLASS_FILE);
  });

  it('flags email-shaped text, including inside a longer name', () => {
    const out = runPhpJson(`${PRELUDE}
      echo json_encode( array_map( [ $N, 'is_email_like' ], [ 'jane@yahoo.com', 'tom nook@island', 'Jane', '@handle', 'a@b' ] ) );`);
    assert.deepStrictEqual(out, [true, true, false, false, true]);
  });

  it('falls back display_name -> nickname -> user_login -> Member', () => {
    const out = runPhpJson(`${PRELUDE}
      $GLOBALS['__meta'][2]['nickname'] = 'Nook';
      $GLOBALS['__meta'][3]['nickname'] = 'sam@aol.com';
      $GLOBALS['__meta'][4]['nickname'] = 'kit@icloud.com';
      echo json_encode( [
        $N::for_user( ${user(1, 'Real Name', 'real@hotmail.com')} ),
        $N::for_user( ${user(2, 'tom@yahoo.com', 'tom@yahoo.com')} ),
        $N::for_user( ${user(3, 'sam@aol.com', 'sam_handle')} ),
        $N::for_user( ${user(4, 'kit@icloud.com', 'kit@icloud.com')} ),
        $N::for_user( null ),
      ] );`);
    assert.deepStrictEqual(out, ['Real Name', 'Nook', 'sam_handle', 'Member', 'Member']);
  });

  it('rewrites wp/v2/users name in view context but not in edit context', () => {
    const out = runPhpJson(`${PRELUDE}
      $f = new $N();
      $u = ${user(5, 'pat@yahoo.com', 'pat@yahoo.com')};
      $view = $f->filter_rest_user( new Fake_Response( [ 'id' => 5, 'name' => 'pat@yahoo.com' ] ), $u, new Fake_Request( 'view' ) );
      $edit = $f->filter_rest_user( new Fake_Response( [ 'id' => 5, 'name' => 'pat@yahoo.com' ] ), $u, new Fake_Request( 'edit' ) );
      $ok   = $f->filter_rest_user( new Fake_Response( [ 'id' => 6, 'name' => 'Pat' ] ), $u, new Fake_Request( 'view' ) );
      echo json_encode( [ $view->data['name'], $edit->data['name'], $ok->data['name'] ] );`);
    assert.deepStrictEqual(out, ['Member', 'pat@yahoo.com', 'Pat']);
  });

  it('rewrites an email-shaped comment author_name from the author account', () => {
    const out = runPhpJson(`${PRELUDE}
      $GLOBALS['__users'][7] = ${user(7, 'lee@yahoo.com', 'leeroy')};
      $f = new $N();
      $member = $f->filter_rest_comment( new Fake_Response( [ 'author_name' => 'lee@yahoo.com' ] ), (object) [ 'user_id' => 7 ], new Fake_Request( 'view' ) );
      $guest  = $f->filter_rest_comment( new Fake_Response( [ 'author_name' => 'guest@aol.com' ] ), (object) [ 'user_id' => 0 ], new Fake_Request( 'view' ) );
      echo json_encode( [ $member->data['author_name'], $guest->data['author_name'] ] );`);
    assert.deepStrictEqual(out, ['leeroy', 'Member']);
  });
});
