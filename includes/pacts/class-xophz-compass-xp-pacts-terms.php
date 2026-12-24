<?php

/**
 * What a Pact says. One version is one JSON document in one canonical form; its SHA-256 is the
 * fingerprint people seal. A draft can be edited. Offering fixes it, and any later change is a new
 * version. Terms name seats, never people.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Terms {

  const MAX_CENTS    = 100000000;
  const MAX_PROMISES = 50;
  const MIN_SEATS    = 2;
  const MAX_SEATS    = 12;

  // ------------------------------------------------------------ the document

  /**
   * Check terms and put them in their one canonical shape, dropping unknown keys.
   *
   * @param bool $is_complete False for a draft, whose title and promises can still be blank.
   * @return array|WP_Error 400 `invalid_terms` naming the `field`.
   */
  public static function normalise( array $raw, bool $is_complete = true ) {
    try {
      $seats = self::seats( $raw['seats'] ?? null );
      $terms = array(
        'schema'          => 1,
        'kit'             => (string) ( Xophz_Compass_Xp_Pacts_Kits::get( is_string( $raw['kit'] ?? null ) ? $raw['kit'] : '' )['id'] ?? 'handshake' ),
        'title'           => self::text( $raw['title'] ?? '', 'title', 191, $is_complete ),
        'summary'         => self::text( $raw['summary'] ?? '', 'summary', 5000, false, true ),
        'seats'           => $seats,
        'promises'        => self::promises( $raw['promises'] ?? array(), array_column( $seats, 'id' ), $is_complete ),
        'money'           => self::money( $raw['money'] ?? array() ),
        'target_date'     => self::date( $raw['target_date'] ?? null, 'target_date' ),
        'checkin_cadence' => self::text( $raw['checkin_cadence'] ?? '', 'checkin_cadence', 100, false ) ?: null,
        'ending'          => self::text( $raw['ending'] ?? '', 'ending', 5000, false, true ),
      );
      if ( $is_complete && empty( $terms['promises'] ) && '' === $terms['summary'] ) {
        self::refuse( 'summary', 'Say what is agreed, or add a promise.' );
      }
      return $terms;
    } catch ( InvalidArgumentException $e ) {
      list( $field, $message ) = explode( '|', $e->getMessage(), 2 );
      return new WP_Error( 'invalid_terms', $message, array( 'status' => 400, 'field' => $field ) );
    }
  }

  /** @throws InvalidArgumentException Always; normalise() turns it into a WP_Error. */
  private static function refuse( string $field, string $message ): void {
    throw new InvalidArgumentException( "{$field}|{$message}" );
  }

  private static function text( $value, string $field, int $max, bool $is_required, bool $has_lines = false ): string {
    if ( null !== $value && ! is_scalar( $value ) ) {
      self::refuse( $field, 'This must be text.' );
    }
    $raw  = (string) $value;
    $text = wp_check_invalid_utf8( $raw );
    if ( '' === $text && '' !== $raw ) {
      self::refuse( $field, 'This text has characters that cannot be read.' );
    }
    $text = str_replace( array( "\r\n", "\r" ), "\n", $text );
    $text = $has_lines ? $text : preg_replace( '/[\n\t]+/u', ' ', $text );
    $text = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text ) );
    if ( mb_strlen( $text, 'UTF-8' ) > $max ) {
      self::refuse( $field, "This can be at most {$max} characters." );
    }
    if ( $is_required && '' === $text ) {
      self::refuse( $field, 'This cannot be empty.' );
    }
    return $text;
  }

  private static function whole_number( $value, string $field, int $max ): int {
    $number = filter_var( $value ?? 0, FILTER_VALIDATE_INT );
    if ( false === $number || is_bool( $value ) || $number < 0 || $number > $max ) {
      self::refuse( $field, "This must be a whole number from 0 to {$max}." );
    }
    return $number;
  }

  private static function date( $value, string $field ): ?string {
    if ( null === $value || '' === $value ) {
      return null;
    }
    $is_date = is_string( $value ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $d ) && checkdate( (int) $d[2], (int) $d[3], (int) $d[1] );
    if ( ! $is_date ) {
      self::refuse( $field, 'This must be a real date, as YYYY-MM-DD.' );
    }
    return $value;
  }

  private static function id( $value, string $field, array $taken, string $prefix ): string {
    if ( null === $value || '' === $value ) {
      for ( $n = 1; in_array( $prefix . $n, $taken, true ); $n++ );
      return $prefix . $n;
    }
    if ( ! is_string( $value ) || ! preg_match( '/^[a-z0-9_-]{1,16}$/', $value ) || in_array( $value, $taken, true ) ) {
      self::refuse( $field, 'Each one needs its own short id.' );
    }
    return $value;
  }

  private static function one_of( $value, array $allowed, string $field ): string {
    if ( ! in_array( $value, $allowed, true ) ) {
      self::refuse( $field, 'Choose one of: ' . implode( ', ', $allowed ) . '.' );
    }
    return $value;
  }

  private static function seats( $raw ): array {
    if ( ! is_array( $raw ) || count( $raw ) < self::MIN_SEATS || count( $raw ) > self::MAX_SEATS ) {
      self::refuse( 'seats', 'A Pact needs between ' . self::MIN_SEATS . ' and ' . self::MAX_SEATS . ' seats.' );
    }
    $seats = array();
    foreach ( array_values( $raw ) as $i => $seat ) {
      $seat    = is_array( $seat ) ? $seat : array();
      $seats[] = array(
        'id'    => self::id( $seat['id'] ?? null, "seats.{$i}.id", array_merge( array_column( $seats, 'id' ), self::given_ids( $raw, $i ) ), 's' ),
        'label' => self::text( $seat['label'] ?? '', "seats.{$i}.label", 60, true ),
      );
    }
    return $seats;
  }

  /** Ids sent after position $i, so one made up for a blank never collides with them. */
  private static function given_ids( array $raw, int $i ): array {
    $item = array_values( $raw )[ $i ];
    return isset( $item['id'] ) && '' !== $item['id'] ? array() : array_filter( array_column( array_filter( $raw, 'is_array' ), 'id' ), 'is_string' );
  }

  private static function promises( $raw, array $seat_ids, bool $is_complete ): array {
    if ( ! is_array( $raw ) || count( $raw ) > self::MAX_PROMISES ) {
      self::refuse( 'promises', 'A Pact can hold up to ' . self::MAX_PROMISES . ' promises.' );
    }
    $promises = array();
    foreach ( array_values( $raw ) as $i => $promise ) {
      $promise = is_array( $promise ) ? $promise : array();
      $by      = self::one_of( $promise['by'] ?? '', $seat_ids, "promises.{$i}.by" );
      $to      = self::one_of( $promise['to'] ?? '', $seat_ids, "promises.{$i}.to" );
      if ( $by === $to ) {
        self::refuse( "promises.{$i}.to", 'A promise is made to someone else, who can say it was kept.' );
      }
      $promises[] = array(
        'id'          => self::id( $promise['id'] ?? null, "promises.{$i}.id", array_merge( array_column( $promises, 'id' ), self::given_ids( $raw, $i ) ), 'p' ),
        'by'          => $by,
        'to'          => $to,
        'what'        => self::text( $promise['what'] ?? '', "promises.{$i}.what", 500, $is_complete ),
        'due'         => self::date( $promise['due'] ?? null, "promises.{$i}.due" ),
        'size'        => self::one_of( $promise['size'] ?? 'small', array_keys( Xophz_Compass_Xp_Hog_Rewards::SIZES ), "promises.{$i}.size" ),
        'value_cents' => self::whole_number( $promise['value_cents'] ?? 0, "promises.{$i}.value_cents", self::MAX_CENTS ),
      );
    }
    return $promises;
  }

  private static function money( $raw ): array {
    if ( ! is_array( $raw ) ) {
      self::refuse( 'money', 'This is not a money section.' );
    }
    return array(
      'billing_type'    => self::one_of( $raw['billing_type'] ?? 'none', array( 'none', 'fixed', 'hourly' ), 'money.billing_type' ),
      'budget_cents'    => self::whole_number( $raw['budget_cents'] ?? 0, 'money.budget_cents', self::MAX_CENTS ),
      'deposit_percent' => self::whole_number( $raw['deposit_percent'] ?? 0, 'money.deposit_percent', 100 ),
    );
  }

  public static function fingerprint( array $terms ): string {
    return hash( 'sha256', Xophz_Compass_Xp_Pacts_Chronicle::canonical_json( $terms ) );
  }

  /**
   * What changed, field by field.
   *
   * @return array<int, array{path:string, kind:string, from:mixed, to:mixed}> kind is added, removed or changed.
   */
  public static function diff( array $from, array $to ): array {
    $changes = array();
    $compare = function ( string $path, $a, $b ) use ( &$changes ) {
      if ( $a !== $b ) {
        $changes[] = array( 'path' => $path, 'kind' => 'changed', 'from' => $a, 'to' => $b );
      }
    };

    foreach ( array( 'title', 'summary', 'target_date', 'checkin_cadence', 'ending' ) as $key ) {
      $compare( $key, $from[ $key ], $to[ $key ] );
    }
    foreach ( array_keys( $to['money'] ) as $key ) {
      $compare( "money.{$key}", $from['money'][ $key ], $to['money'][ $key ] );
    }
    foreach ( array( 'seats', 'promises' ) as $list ) {
      $before = array_column( $from[ $list ], null, 'id' );
      $after  = array_column( $to[ $list ], null, 'id' );
      foreach ( $after as $id => $item ) {
        if ( ! isset( $before[ $id ] ) ) {
          $changes[] = array( 'path' => "{$list}.{$id}", 'kind' => 'added', 'from' => null, 'to' => $item );
          continue;
        }
        foreach ( array_keys( $item ) as $key ) {
          $compare( "{$list}.{$id}.{$key}", $before[ $id ][ $key ], $item[ $key ] );
        }
      }
      foreach ( array_diff_key( $before, $after ) as $id => $item ) {
        $changes[] = array( 'path' => "{$list}.{$id}", 'kind' => 'removed', 'from' => $item, 'to' => null );
      }
    }
    return $changes;
  }

  // ---------------------------------------------------------------- versions

  public static function get_version( string $sprint_id, int $version ): ?array {
    global $wpdb;
    $p   = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p['terms']} WHERE sprint_id = %s AND version = %d", $sprint_id, $version ), ARRAY_A );
    return is_array( $row ) ? self::format( $row ) : null;
  }

  /** @return array<int, string> By version, worked out from the saved words, not the saved fingerprint. */
  public static function fingerprints( string $sprint_id ): array {
    global $wpdb;
    $p    = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT version, terms_json FROM {$p['terms']} WHERE sprint_id = %s", $sprint_id ), ARRAY_A );
    return array_map( function ( $json ) {
      return hash( 'sha256', $json );
    }, array_column( $rows, 'terms_json', 'version' ) );
  }

  /** The version in force and the one being written or offered, either of which may be null. */
  public static function current( string $sprint_id ): array {
    global $wpdb;
    $p    = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $rows = $wpdb->get_results(
      $wpdb->prepare( "SELECT * FROM {$p['terms']} WHERE sprint_id = %s AND state IN ('sealed', 'draft', 'offered')", $sprint_id ),
      ARRAY_A
    );
    $current = array( 'sealed' => null, 'open' => null );
    foreach ( $rows as $row ) {
      $current[ 'sealed' === $row['state'] ? 'sealed' : 'open' ] = self::format( $row );
    }
    return $current;
  }

  private static function format( array $row ): array {
    return array(
      'version'        => (int) $row['version'],
      'state'          => (string) $row['state'],
      'fingerprint'    => (string) $row['fingerprint'],
      'terms'          => json_decode( (string) $row['terms_json'], true ),
      'author_id'      => (int) $row['author_id'],
      'author'         => Xophz_Compass_Xp_Sprints_Store::public_name( (int) $row['author_id'] ),
      'declined_by'    => (int) $row['declined_by'],
      'decline_reason' => (string) $row['decline_reason'],
      'offered_at'     => $row['offered_at'] ? mysql_to_rfc3339( $row['offered_at'] ) . 'Z' : null,
    );
  }

  /** 409 when new terms change or drop a promise that was already accepted, else null. */
  public static function accepted_promise_error( string $sprint_id, array $terms ): ?WP_Error {
    global $wpdb;
    $t        = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $accepted = $wpdb->get_col( $wpdb->prepare( "SELECT promise_id FROM {$t['quests']} WHERE sprint_id = %s AND promise_id <> '' AND status = 'verified'", $sprint_id ) );
    $sealed   = $accepted ? self::current( $sprint_id )['sealed'] : null;
    if ( ! $sealed ) {
      return null;
    }
    $before = array_column( $sealed['terms']['promises'], null, 'id' );
    $after  = array_column( $terms['promises'], null, 'id' );
    foreach ( $accepted as $id ) {
      // Saved terms come back with their fields in another order, so compare them the way seals do.
      $is_same = isset( $before[ $id ], $after[ $id ] )
        && Xophz_Compass_Xp_Pacts_Chronicle::canonical_json( $before[ $id ] ) === Xophz_Compass_Xp_Pacts_Chronicle::canonical_json( $after[ $id ] );
      if ( isset( $before[ $id ] ) && ! $is_same ) {
        return new WP_Error( 'promise_accepted', 'A promise that was already accepted cannot be changed or removed.', array( 'status' => 409, 'promise_id' => $id ) );
      }
    }
    return null;
  }

  // The methods below run inside Chronicle::transact, after Rules has allowed the action.

  /** Save the open draft, or start the next version. An offered version is withdrawn first. */
  public static function save_draft( array $row, int $user_id, array $terms ) {
    $id    = (string) $row['id'];
    $error = self::accepted_promise_error( $id, $terms );
    if ( $error ) {
      return $error;
    }

    $current = self::current( $id );
    if ( $current['open'] && 'draft' === $current['open']['state'] ) {
      self::update_version( $id, $current['open']['version'], self::document( $terms ) );
    } else {
      if ( $current['open'] ) {
        self::retire_offer( $row, $current['open'], $user_id );
      }
      self::insert_version( $id, $user_id, $terms );
    }
    self::after_open_change( $row, $current['sealed'], $terms );
    return true;
  }

  public static function offer( array $row, int $user_id ) {
    $id    = (string) $row['id'];
    $open  = self::current( $id )['open'];
    $terms = self::normalise( $open['terms'] );
    $error = is_wp_error( $terms ) ? $terms : self::accepted_promise_error( $id, $terms );
    if ( $error ) {
      return $error;
    }
    self::update_version( $id, $open['version'], array( 'state' => 'offered', 'offered_at' => gmdate( 'Y-m-d H:i:s' ) ) );
    self::update_sprint( $id, array( 'offered_version' => $open['version'] ) + ( self::is_unsealed_draft( $row ) ? array( 'status' => 'offered' ) : array() ) );
    Xophz_Compass_Xp_Pacts_Chronicle::append( $id, $user_id, 'offered', array( 'version' => $open['version'], 'fingerprint' => $open['fingerprint'] ) );
    return true;
  }

  /** Take back the open version. Before anything is sealed, its words carry on as a new draft. */
  public static function withdraw( array $row, int $user_id ): bool {
    $id      = (string) $row['id'];
    $current = self::current( $id );
    $open    = $current['open'];
    self::retire_offer( $row, $open, $user_id );
    self::continue_or_drop( $row, $current );
    return true;
  }

  /** Someone at the table says no to the offered version. */
  public static function decline( array $row, int $user_id, string $reason ): bool {
    $id      = (string) $row['id'];
    $current = self::current( $id );
    $open    = $current['open'];
    self::update_version( $id, $open['version'], array( 'state' => 'withdrawn', 'declined_by' => $user_id, 'decline_reason' => $reason ) );
    Xophz_Compass_Xp_Pacts_Chronicle::append( $id, $user_id, 'declined', array( 'version' => $open['version'] ) );
    self::continue_or_drop( $row, $current );
    return true;
  }

  private static function retire_offer( array $row, array $open, int $user_id ): void {
    self::update_version( (string) $row['id'], $open['version'], array( 'state' => 'withdrawn' ) );
    self::update_sprint( (string) $row['id'], array( 'offered_version' => 0 ) );
    Xophz_Compass_Xp_Pacts_Chronicle::append( (string) $row['id'], $user_id, 'withdrawn', array( 'version' => $open['version'] ) );
  }

  /** The Pact is finishing: an open change no longer waits for anyone. */
  public static function retire_open( array $row, int $user_id ): void {
    $current = self::current( (string) $row['id'] );
    if ( ! $current['open'] ) {
      return;
    }
    self::retire_offer( $row, $current['open'], $user_id );
    if ( $current['sealed'] ) {
      Xophz_Compass_Xp_Pacts_Seats::sync( (string) $row['id'], $current['sealed']['terms'], null );
    }
  }

  private static function continue_or_drop( array $row, array $current ): void {
    $id = (string) $row['id'];
    self::update_sprint( $id, array( 'offered_version' => 0 ) );
    if ( $current['sealed'] ) {
      Xophz_Compass_Xp_Pacts_Seats::sync( $id, $current['sealed']['terms'], null );
      return;
    }
    self::insert_version( $id, $current['open']['author_id'], $current['open']['terms'] );
    self::after_open_change( $row, null, $current['open']['terms'] );
  }

  private static function after_open_change( array $row, ?array $sealed, array $terms ): void {
    Xophz_Compass_Xp_Pacts_Seats::sync( (string) $row['id'], $sealed['terms'] ?? null, $terms );
    if ( self::is_unsealed_draft( $row ) ) {
      self::update_sprint( (string) $row['id'], array( 'status' => 'draft', 'title' => sanitize_text_field( $terms['title'] ) ) );
    }
  }

  /** True for a Pact that began as a draft. A written-up older Sprint stays active meanwhile. */
  private static function is_unsealed_draft( array $row ): bool {
    return in_array( $row['status'], array( 'draft', 'offered' ), true );
  }

  private static function document( array $terms ): array {
    return array( 'terms_json' => Xophz_Compass_Xp_Pacts_Chronicle::canonical_json( $terms ), 'fingerprint' => self::fingerprint( $terms ) );
  }

  public static function insert_version( string $sprint_id, int $author_id, array $terms ): void {
    global $wpdb;
    $p    = Xophz_Compass_Xp_Pacts_Schema::table_names();
    $next = 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(version) FROM {$p['terms']} WHERE sprint_id = %s", $sprint_id ) );
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->insert(
      $p['terms'],
      array( 'sprint_id' => $sprint_id, 'version' => $next, 'state' => 'draft', 'author_id' => $author_id, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) + self::document( $terms )
    ) );
  }

  public static function update_version( string $sprint_id, int $version, array $changes ): void {
    global $wpdb;
    $p = Xophz_Compass_Xp_Pacts_Schema::table_names();
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->update( $p['terms'], $changes, array( 'sprint_id' => $sprint_id, 'version' => $version ) ) );
  }

  public static function update_sprint( string $sprint_id, array $changes ): void {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();
    Xophz_Compass_Xp_Pacts_Chronicle::must( $wpdb->update( $t['sprints'], $changes, array( 'id' => $sprint_id ) ) );
  }

  /** Version 1 for a Sprint from before Pacts, from what it already says. */
  public static function from_sprint( array $row ): array {
    $is_paid = 'none' !== $row['billing_type'];
    $kit     = Xophz_Compass_Xp_Pacts_Kits::get( $is_paid ? 'client_project' : 'handshake' );
    return array(
      'kit'             => $kit['id'],
      'title'           => (string) $row['title'],
      'money'           => array(
        'billing_type'    => (string) $row['billing_type'],
        'budget_cents'    => min( self::MAX_CENTS, max( 0, (int) $row['budget_cents'] ) ),
        'deposit_percent' => $is_paid ? max( 0, min( 100, (int) $row['deposit_percent'] ) ) : 0,
      ),
      'target_date'     => $row['target_date'] ?: null,
      'checkin_cadence' => (string) ( $row['checkin_cadence'] ?? '' ),
    ) + $kit['terms'];
  }
}
