<?php

/**
 * A Pact's history: numbered events, each holding the hash of the one before it.
 *
 * A change and the event describing it are saved together inside transact(), or neither is. Events
 * are only ever added. The Pact's row also keeps the latest number and hash, so removing the newest
 * events shows too. Someone with full database access could still rebuild the whole chain.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Chronicle {

  const TYPES = array(
    'opened', 'created', 'joined', 'seated', 'seat_cleared', 'offered', 'sealed', 'declined', 'withdrawn', 'took_effect',
    'submitted', 'accepted', 'sent_back', 'marked_done', 'ledger_added', 'ledger_confirmed', 'ledger_reversed',
    'dispute_opened', 'resolution_proposed', 'dispute_resolved', 'dispute_withdrawn',
    'outcome_confirmed', 'checkin', 'proven', 'closed', 'ended',
  );

  const FIRST_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

  /** The Sprint whose transaction is open in this process, with its latest seq and hash. */
  private static $open = null;

  /**
   * Run $work with the Pact's row locked, saving everything it does or nothing. A finished Pact is
   * refused here, once, for every kind of change.
   *
   * @param callable      $work   Gets the locked row. Returning a WP_Error undoes everything.
   * @param callable|null $create Inserts the row first, for a new Sprint.
   * @return mixed|WP_Error What $work returned, or the error.
   */
  public static function transact( string $sprint_id, callable $work, ?callable $create = null, bool $allow_finished = false ) {
    global $wpdb;
    if ( null !== self::$open ) {
      throw new LogicException( 'A Pact transaction is already open.' );
    }

    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $wpdb->query( 'START TRANSACTION' );
    try {
      if ( $create ) {
        $create();
      }
      $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['sprints']} WHERE id = %s FOR UPDATE", $sprint_id ), ARRAY_A );
      if ( ! is_array( $row ) ) {
        $result = '' === $wpdb->last_error
          ? new WP_Error( 'not_found', 'Pact not found.', array( 'status' => 404 ) )
          : new WP_Error( 'pact_busy', 'Someone else is changing this Pact. Try again.', array( 'status' => 503 ) );
      } elseif ( ! $allow_finished && self::is_finished( $row ) ) {
        $result = self::finished_error();
      } else {
        self::$open = array( 'id' => $sprint_id, 'seq' => (int) $row['chronicle_seq'], 'hash' => (string) $row['chronicle_hash'] );
        $result     = $work( $row );
      }
    } catch ( Throwable $e ) {
      error_log( 'Xophz Compass XP: Pact change undone: ' . $e->getMessage() );
      $result = new WP_Error( 'pact_not_saved', 'That could not be saved. Nothing was changed.', array( 'status' => 500 ) );
    } finally {
      self::$open = null;
    }

    if ( is_wp_error( $result ) ) {
      $wpdb->query( 'ROLLBACK' );
      return $result;
    }
    if ( false === $wpdb->query( 'COMMIT' ) ) {
      return new WP_Error( 'pact_not_saved', 'That could not be saved. Nothing was changed.', array( 'status' => 500 ) );
    }
    return $result;
  }

  /** Closed and ended Pacts are read-only. Sprints without terms keep their old behaviour. */
  public static function is_finished( array $row ): bool {
    return '' !== (string) $row['kit'] && in_array( $row['status'], array( 'closed', 'ended', 'archived' ), true );
  }

  public static function finished_error(): WP_Error {
    return new WP_Error( 'pact_finished', 'This Pact is finished and can no longer be changed.', array( 'status' => 409 ) );
  }

  /** Stop the transaction when a write failed. Returns how many rows it changed. */
  public static function must( $written ): int {
    if ( false === $written ) {
      global $wpdb;
      throw new RuntimeException( 'Database write failed: ' . $wpdb->last_error );
    }
    return (int) $written;
  }

  /**
   * Add one event. The payload holds ids, amounts and fingerprints, never names or notes, so erasing
   * a person's data leaves the chain intact.
   */
  public static function append( string $sprint_id, int $actor_id, string $type, array $payload ): array {
    if ( null === self::$open || self::$open['id'] !== $sprint_id ) {
      throw new LogicException( 'Chronicle events are only added inside transact().' );
    }
    if ( ! in_array( $type, self::TYPES, true ) ) {
      throw new InvalidArgumentException( "Unknown Chronicle event: {$type}" );
    }
    // A Sprint from before Pacts: say where its history starts, and make up nothing before that.
    if ( 0 === self::$open['seq'] && ! in_array( $type, array( 'opened', 'created' ), true ) ) {
      self::append( $sprint_id, 0, 'opened', array() );
    }

    global $wpdb;
    $t     = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $p     = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $prev  = self::$open['hash'] ?: self::FIRST_HASH;
    $event = array(
      'sprint_id'    => $sprint_id,
      'seq'          => self::$open['seq'] + 1,
      'actor_id'     => $actor_id,
      'type'         => $type,
      'payload_json' => self::canonical_json( $payload ),
      'prev_hash'    => $prev,
      'created_at'   => gmdate( 'Y-m-d H:i:s' ),
    );
    $event['hash'] = self::hash_event( $prev, $event );

    self::must( $wpdb->insert( $p['events'], $event ) );
    self::must( $wpdb->update( $t['sprints'], array( 'chronicle_seq' => $event['seq'], 'chronicle_hash' => $event['hash'] ), array( 'id' => $sprint_id ) ) );
    self::$open['seq']  = $event['seq'];
    self::$open['hash'] = $event['hash'];
    return $event;
  }

  private static function hash_event( string $prev_hash, array $event ): string {
    return hash( 'sha256', $prev_hash . "\n" . self::canonical_json( array(
      (string) $event['sprint_id'],
      (int) $event['seq'],
      (int) $event['actor_id'],
      (string) $event['type'],
      json_decode( (string) $event['payload_json'], true ),
      (string) $event['created_at'],
    ) ) );
  }

  /** One way to write a value as JSON: keys sorted at every level, UTF-8 as is, no spaces. */
  public static function canonical_json( $value ): string {
    return (string) json_encode( self::sort_keys( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR );
  }

  private static function sort_keys( $value ) {
    if ( ! is_array( $value ) ) {
      return $value;
    }
    if ( array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
      ksort( $value, SORT_STRING );
    }
    return array_map( array( __CLASS__, 'sort_keys' ), $value );
  }

  /**
   * Check the whole chain, and that the terms it names still say what was offered and sealed.
   *
   * @return array{ok:bool, broken_at:?int, count:int} broken_at is the first number that no longer holds.
   */
  public static function verify( string $sprint_id ): array {
    global $wpdb;
    $p      = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $events = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p['events']} WHERE sprint_id = %s ORDER BY seq ASC", $sprint_id ), ARRAY_A );
    $row    = Xophz_Compass_Xp_Sprints_Store::get_sprint_row( $sprint_id );
    $prev   = self::FIRST_HASH;
    $count  = count( $events );
    $terms  = Xophz_Compass_Xp_Pacts_Terms::fingerprints( $sprint_id );

    foreach ( $events as $index => $event ) {
      $is_next   = (int) $event['seq'] === $index + 1;
      $is_intact = $is_next && $event['prev_hash'] === $prev && hash_equals( self::hash_event( $prev, $event ), (string) $event['hash'] );
      if ( ! $is_intact || ! self::terms_hold( $event, $terms ) ) {
        return array( 'ok' => false, 'broken_at' => $index + 1, 'count' => $count );
      }
      $prev = (string) $event['hash'];
    }

    $expected = $row ? (int) $row['chronicle_seq'] : 0;
    $is_whole = $expected === $count && ( 0 === $count || ( $row && $row['chronicle_hash'] === $prev ) );
    return array( 'ok' => $is_whole, 'broken_at' => $is_whole ? null : min( $expected, $count ) + 1, 'count' => $count );
  }

  /** Whether the terms an event names, if any, are still the ones it was about. */
  private static function terms_hold( array $event, array $fingerprints ): bool {
    $payload = (array) json_decode( (string) $event['payload_json'], true );
    return ! isset( $payload['version'], $payload['fingerprint'] )
      || ( $fingerprints[ (int) $payload['version'] ] ?? '' ) === $payload['fingerprint'];
  }

  /** Newest first. $before_seq 0 starts at the latest. */
  public static function list( string $sprint_id, int $before_seq, int $limit ): array {
    global $wpdb;
    $p    = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $rows = $wpdb->get_results(
      $wpdb->prepare(
        "SELECT seq, actor_id, type, payload_json, hash, created_at FROM {$p['events']}
         WHERE sprint_id = %s AND ( %d = 0 OR seq < %d ) ORDER BY seq DESC LIMIT %d",
        $sprint_id,
        $before_seq,
        $before_seq,
        max( 1, min( 100, $limit ) )
      ),
      ARRAY_A
    );
    return array_map( function ( $row ) {
      return array(
        'seq'        => (int) $row['seq'],
        'actor_id'   => (int) $row['actor_id'],
        'actor'      => (int) $row['actor_id'] > 0 ? Xophz_Compass_Xp_Sprints_Store::public_name( (int) $row['actor_id'] ) : '',
        'type'       => (string) $row['type'],
        'payload'    => (array) json_decode( (string) $row['payload_json'], true ),
        'hash'       => (string) $row['hash'],
        'created_at' => mysql_to_rfc3339( $row['created_at'] ) . 'Z',
      );
    }, $rows );
  }

  /** Give a Sprint from before Pacts its first event, so its history has a start. */
  public static function ensure_opened( array $row ): void {
    if ( (int) $row['chronicle_seq'] > 0 ) {
      return;
    }
    $id = (string) $row['id'];
    self::transact( $id, function ( $locked ) use ( $id ) {
      return (int) $locked['chronicle_seq'] > 0 ? true : self::append( $id, 0, 'opened', array() );
    }, null, true );
  }
}
