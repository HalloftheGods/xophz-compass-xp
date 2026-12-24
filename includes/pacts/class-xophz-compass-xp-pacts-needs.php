<?php

/**
 * What waits on one person across all their Pacts, one query for each kind.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Needs {

  const LIMIT = 50;

  /** @return array{seals:array, proofs:array, payments:array, disputes:array, total:int} */
  public static function of( int $user_id ): array {
    $needs = array(
      'seals'    => self::seals( $user_id ),
      'proofs'   => self::proofs( $user_id ),
      'payments' => self::payments( $user_id ),
      'disputes' => self::disputes( $user_id ),
    );
    return $needs + array( 'total' => array_sum( array_map( 'count', $needs ) ) );
  }

  private static function fetch( string $sql, array $values, callable $format ): array {
    global $wpdb;
    $rows = $wpdb->get_results( $wpdb->prepare( $sql . ' LIMIT ' . self::LIMIT, $values ), ARRAY_A );
    return array_map( function ( $row ) use ( $format ) {
      return array( 'sprint_id' => (string) $row['sprint_id'], 'title' => (string) $row['title'] ) + $format( $row );
    }, $rows );
  }

  private static function tables(): array {
    return Xophz_Compass_Xp_Sprints_Schema::table_names() + Xophz_Compass_Xp_Pacts_Schema::table_names();
  }

  /** The seat rows cover everyone who has to seal, so a seat without a seal is one that is waited for. */
  private static function seals( int $user_id ): array {
    $t = self::tables();
    return self::fetch(
      "SELECT s.id AS sprint_id, v.terms_json, v.version, v.fingerprint, v.author_id, v.offered_at, s.sealed_version, st.seat_id,
              JSON_UNQUOTE( JSON_EXTRACT( v.terms_json, '$.title' ) ) AS title
       FROM {$t['seats']} st
       JOIN {$t['sprints']} s ON s.id = st.sprint_id AND s.offered_version > 0 AND s.status IN ('offered', 'active', 'proven')
       JOIN {$t['terms']} v ON v.sprint_id = s.id AND v.version = s.offered_version
       LEFT JOIN {$t['seals']} x ON x.sprint_id = s.id AND x.version = v.version AND x.seat_id = st.seat_id
       WHERE st.user_id = %d AND x.id IS NULL ORDER BY v.offered_at ASC",
      array( $user_id ),
      function ( $row ) {
        return array(
          'version'     => (int) $row['version'],
          'fingerprint' => (string) $row['fingerprint'],
          'terms'       => json_decode( (string) $row['terms_json'], true ),
          'seat_id'     => (string) $row['seat_id'],
          'is_change'   => (int) $row['sealed_version'] > 0,
          'author'      => Xophz_Compass_Xp_Sprints_Store::public_name( (int) $row['author_id'] ),
          'offered_at'  => mysql_to_rfc3339( $row['offered_at'] ) . 'Z',
        );
      }
    );
  }

  /** The same rule as Access::reviews_quest: whoever it was promised to, or for a task anyone else on the roster. */
  private static function proofs( int $user_id ): array {
    $t = self::tables();
    return self::fetch(
      "SELECT q.sprint_id, s.title, q.id AS quest_id, q.title AS what, q.promise_id, q.submitted_by, w.note, w.url
       FROM {$t['quests']} q
       JOIN {$t['sprints']} s ON s.id = q.sprint_id AND s.status IN ('draft', 'offered', 'active', 'proven')
       LEFT JOIN {$t['sprint_members']} m ON m.sprint_id = q.sprint_id AND m.user_id = %d
       LEFT JOIN {$t['proofs']} w ON w.quest_id = q.id AND w.result = 'waiting'
       WHERE q.status = 'submitted' AND q.assignee_id <> %d AND q.submitted_by <> %d
         AND ( ( q.promise_id <> '' AND q.accepter_id = %d ) OR ( q.promise_id = '' AND m.user_id IS NOT NULL ) )
       ORDER BY q.submitted_at ASC",
      array( $user_id, $user_id, $user_id, $user_id ),
      function ( $row ) {
        return array(
          'quest_id'   => (string) $row['quest_id'],
          'what'       => (string) $row['what'],
          'is_promise' => '' !== $row['promise_id'],
          'author'     => Xophz_Compass_Xp_Sprints_Store::public_name( (int) $row['submitted_by'] ),
          'note'       => (string) $row['note'],
          'url'        => (string) $row['url'],
        );
      }
    );
  }

  /** The same rule as Access::can_confirm_entry: the seats once sealed, before that leads and clients. */
  private static function payments( int $user_id ): array {
    $t = self::tables();
    return self::fetch(
      "SELECT e.sprint_id, s.title, e.id AS entry_id, e.description, e.amount_cents, e.entry_type, e.created_by
       FROM {$t['sprint_ledger']} e
       JOIN {$t['sprints']} s ON s.id = e.sprint_id AND s.status IN ('draft', 'offered', 'active', 'proven')
       LEFT JOIN {$t['sprint_members']} m ON m.sprint_id = e.sprint_id AND m.user_id = %d
       LEFT JOIN {$t['seats']} st ON st.sprint_id = e.sprint_id AND st.user_id = %d AND st.is_pending = 0
       WHERE e.confirmation = 'awaiting' AND e.created_by <> %d
         AND ( ( s.sealed_version > 0 AND st.id IS NOT NULL ) OR ( s.sealed_version = 0 AND m.role IN ('lead', 'client_guest') ) )
       ORDER BY e.created_at ASC",
      array( $user_id, $user_id, $user_id ),
      function ( $row ) {
        return array(
          'entry_id'     => (string) $row['entry_id'],
          'what'         => (string) $row['description'],
          'amount_cents' => (int) $row['amount_cents'],
          'entry_type'   => (string) $row['entry_type'],
          'author'       => Xophz_Compass_Xp_Sprints_Store::public_name( (int) $row['created_by'] ),
        );
      }
    );
  }

  /** Disputes this person could answer, or whose resolution they could accept. */
  private static function disputes( int $user_id ): array {
    $t = self::tables();
    return self::fetch(
      "SELECT d.sprint_id, s.title, d.id AS dispute_id, d.reason, d.resolution, d.state, d.opened_by
       FROM {$t['disputes']} d
       JOIN {$t['sprints']} s ON s.id = d.sprint_id AND s.status IN ('active', 'proven')
       JOIN {$t['seats']} st ON st.sprint_id = d.sprint_id AND st.user_id = %d AND st.is_pending = 0
       WHERE ( d.state = 'open' AND d.opened_by <> %d )
          OR ( d.state = 'proposed' AND d.proposed_by <> %d AND ( d.opened_by = %d OR d.opened_by = d.proposed_by ) )
       ORDER BY d.created_at ASC",
      array( $user_id, $user_id, $user_id, $user_id ),
      function ( $row ) {
        return array(
          'dispute_id' => (string) $row['dispute_id'],
          'reason'     => (string) $row['reason'],
          'resolution' => (string) $row['resolution'],
          'state'      => (string) $row['state'],
          'author'     => Xophz_Compass_Xp_Sprints_Store::public_name( (int) $row['opened_by'] ),
        );
      }
    );
  }
}
