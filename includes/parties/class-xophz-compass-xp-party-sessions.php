<?php
/**
 * Party Archetypes, Invite Codes, Game-Night Events, and Match Stat Ledger.
 *
 * Keeps Xophz_Compass_Xp_Parties focused while powering Gaming/LAN, Academic,
 * and Builder party workflows with live XP/GP rewards.
 */
class Xophz_Compass_Xp_Party_Sessions {
  const META_ARCHETYPE   = '_hall_party_archetype';
  const META_INVITE_CODE = '_hall_party_invite_code';
  const META_EVENTS      = '_hall_party_events';
  const META_MATCHES     = '_hall_party_matches';

  /** Set once retire_seen_codes has finished on this site. */
  const OPTION_CODES_RETIRED = 'xophz_xp_party_codes_retired';

  const ARCHETYPES = array( 'gaming', 'academic', 'builder', 'organization', 'family', 'company' );
  const RSVP_STATES = array( 'going', 'maybe', 'out' );

  /** Only members see these in the list, and only the invite code lets anyone in. */
  const UNLISTED_ARCHETYPES = array( 'family', 'company' );

  /** How long after its start an event still counts as upcoming, as in the Hall app. */
  const EVENT_GRACE = 6 * HOUR_IN_SECONDS;

  public static function sanitize_archetype( string $raw ): string {
    $clean = strtolower( sanitize_key( $raw ) );
    return in_array( $clean, self::ARCHETYPES, true ) ? $clean : 'builder';
  }

  public static function is_unlisted( int $post_id ): bool {
    return in_array( (string) get_post_meta( $post_id, self::META_ARCHETYPE, true ), self::UNLISTED_ARCHETYPES, true );
  }

  public static function ensure_invite_code( int $post_id ): string {
    $existing = (string) get_post_meta( $post_id, self::META_INVITE_CODE, true );
    return '' !== $existing ? $existing : self::rotate_invite_code( $post_id );
  }

  /** Gives the party a new invite code; the old one stops working. */
  public static function rotate_invite_code( int $post_id ): string {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $token = '';
    for ( $i = 0; $i < 6; $i++ ) {
      $token .= $chars[ wp_rand( 0, strlen( $chars ) - 1 ) ];
    }
    $code = 'HOG-' . $token;
    update_post_meta( $post_id, self::META_INVITE_CODE, $code );
    return $code;
  }

  /**
   * Once per site: new codes for every Family and Company party, whatever its post status. The lock
   * keeps two first requests from each handing out a code that the other then replaces.
   */
  public static function retire_seen_codes(): void {
    if ( get_option( self::OPTION_CODES_RETIRED ) ) {
      return;
    }
    global $wpdb;
    $lock = 'xp_party_codes_' . get_current_blog_id();
    if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) ) {
      return;
    }
    // Read past the option cache: another request may have finished since this one started.
    $is_done = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_CODES_RETIRED ) );
    if ( ! $is_done ) {
      $party_ids = get_posts( array(
        'post_type'      => Xophz_Compass_Xp_Parties::CPT,
        'post_status'    => array_values( get_post_stati() ),
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'meta_query'     => array(
          array( 'key' => self::META_ARCHETYPE, 'value' => self::UNLISTED_ARCHETYPES, 'compare' => 'IN' ),
        ),
      ) );
      array_map( array( __CLASS__, 'rotate_invite_code' ), $party_ids );
      update_option( self::OPTION_CODES_RETIRED, gmdate( 'c' ), true );
    }
    $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
  }

  public static function find_party_by_code( string $raw_code ) {
    $code = strtoupper( sanitize_text_field( trim( $raw_code ) ) );
    if ( '' === $code ) {
      return new WP_Error( 'missing_code', 'An invite code is required.', array( 'status' => 400 ) );
    }
    $matches = get_posts( array(
      'post_type'      => Xophz_Compass_Xp_Parties::CPT,
      'post_status'    => 'publish',
      'posts_per_page' => 1,
      'meta_query'     => array(
        array(
          'key'   => self::META_INVITE_CODE,
          'value' => $code,
        ),
      ),
    ) );
    if ( empty( $matches ) ) {
      return new WP_Error( 'invite_not_found', 'No active party matches that invite code.', array( 'status' => 404 ) );
    }
    return $matches[0];
  }

  public static function read_list( int $post_id, string $key ): array {
    $raw = get_post_meta( $post_id, $key, true );
    return is_array( $raw ) ? $raw : array();
  }

  public static function create_event( int $post_id, int $user_id, array $params ) {
    $title = sanitize_text_field( (string) ( $params['title'] ?? '' ) );
    if ( '' === $title ) {
      return new WP_Error( 'missing_event_title', 'An event title is required.', array( 'status' => 400 ) );
    }

    $events = self::read_list( $post_id, self::META_EVENTS );
    $event  = array(
      'id'          => 'ev_' . substr( md5( uniqid( '', true ) ), 0, 8 ),
      'title'       => $title,
      'activity'    => sanitize_text_field( (string) ( $params['activity'] ?? '' ) ),
      'starts_at'   => sanitize_text_field( (string) ( $params['starts_at'] ?? '' ) ),
      'location'    => sanitize_text_field( (string) ( $params['location'] ?? '' ) ),
      'notes'       => sanitize_textarea_field( (string) ( $params['notes'] ?? '' ) ),
      'created_by'  => $user_id,
      'created_at'  => gmdate( 'c' ),
      'rsvps'       => array( (string) $user_id => 'going' ),
    );

    array_unshift( $events, $event );
    $events = array_slice( $events, 0, 40 );
    update_post_meta( $post_id, self::META_EVENTS, $events );

    Xophz_Compass_Xp_Players::add_currency( $user_id, 20, 0, 10 );
    return $event;
  }

  public static function set_rsvp( int $post_id, int $user_id, string $event_id, string $raw_status ) {
    $status = strtolower( sanitize_key( $raw_status ) );
    if ( ! in_array( $status, self::RSVP_STATES, true ) ) {
      $status = 'going';
    }

    $events = self::read_list( $post_id, self::META_EVENTS );
    $found  = false;
    $is_new = false;

    foreach ( $events as &$event ) {
      if ( (string) ( $event['id'] ?? '' ) === $event_id ) {
        $found = true;
        $rsvps = isset( $event['rsvps'] ) && is_array( $event['rsvps'] ) ? $event['rsvps'] : array();
        $key   = (string) $user_id;
        if ( ! isset( $rsvps[ $key ] ) ) {
          $is_new = true;
        }
        $rsvps[ $key ]  = $status;
        $event['rsvps'] = $rsvps;
        break;
      }
    }
    unset( $event );

    if ( ! $found ) {
      return new WP_Error( 'event_not_found', 'Party event not found.', array( 'status' => 404 ) );
    }

    update_post_meta( $post_id, self::META_EVENTS, $events );
    if ( $is_new && 'going' === $status ) {
      Xophz_Compass_Xp_Players::add_currency( $user_id, 10, 0, 5 );
    }
    return true;
  }

  public static function log_match( int $post_id, int $user_id, array $members, array $params ) {
    $game = sanitize_text_field( (string) ( $params['game'] ?? '' ) );
    if ( '' === $game ) {
      return new WP_Error( 'missing_game', 'A game or session name is required.', array( 'status' => 400 ) );
    }

    $member_ids = array_map( function ( $m ) {
      return (int) ( $m['user_id'] ?? 0 );
    }, $members );

    $raw_players = is_array( $params['player_ids'] ?? null ) ? $params['player_ids'] : array();
    $player_ids  = array();
    foreach ( $raw_players as $pid ) {
      $uid = (int) $pid;
      if ( $uid > 0 && in_array( $uid, $member_ids, true ) ) {
        $player_ids[] = $uid;
      }
    }
    if ( empty( $player_ids ) ) {
      $player_ids = array_values( array_filter( $member_ids ) );
    }
    $player_ids = array_values( array_unique( $player_ids ) );

    $winner_id = (int) ( $params['winner_id'] ?? 0 );
    if ( $winner_id > 0 && ! in_array( $winner_id, $player_ids, true ) ) {
      $player_ids[] = $winner_id;
    }

    $mvp_id = (int) ( $params['mvp_id'] ?? 0 );
    if ( $mvp_id > 0 && ! in_array( $mvp_id, $player_ids, true ) ) {
      $mvp_id = 0;
    }

    $raw_loadouts = is_array( $params['loadouts'] ?? null ) ? $params['loadouts'] : array();
    $loadouts     = array();
    foreach ( $raw_loadouts as $k => $v ) {
      $uid  = (int) $k;
      $text = sanitize_text_field( (string) $v );
      if ( $uid > 0 && '' !== $text ) {
        $loadouts[ (string) $uid ] = $text;
      }
    }

    $matches = self::read_list( $post_id, self::META_MATCHES );
    $entry   = array(
      'id'         => 'mt_' . substr( md5( uniqid( '', true ) ), 0, 8 ),
      'game'       => $game,
      'event_id'   => sanitize_text_field( (string) ( $params['event_id'] ?? '' ) ),
      'player_ids' => $player_ids,
      'winner_id'  => $winner_id,
      'mvp_id'     => $mvp_id,
      'loadouts'   => $loadouts,
      'notes'      => sanitize_textarea_field( (string) ( $params['notes'] ?? '' ) ),
      'logged_by'  => $user_id,
      'played_at'  => gmdate( 'c' ),
    );

    array_unshift( $matches, $entry );
    $matches = array_slice( $matches, 0, 100 );
    update_post_meta( $post_id, self::META_MATCHES, $matches );

    foreach ( $player_ids as $pid ) {
      if ( $pid === $winner_id ) {
        Xophz_Compass_Xp_Players::add_currency( $pid, 30, 0, 15 );
      } else {
        Xophz_Compass_Xp_Players::add_currency( $pid, 15, 0, 5 );
      }
    }
    if ( $mvp_id > 0 ) {
      Xophz_Compass_Xp_Players::add_currency( $mvp_id, 10, 0, 5 );
    }

    return $entry;
  }

  public static function hydrate_events( array $events ): array {
    $out = array();
    foreach ( $events as $ev ) {
      $rsvps = isset( $ev['rsvps'] ) && is_array( $ev['rsvps'] ) ? $ev['rsvps'] : array();
      $going = array();
      $maybe = array();
      foreach ( $rsvps as $uid_str => $st ) {
        $uid = (int) $uid_str;
        if ( 'going' === $st ) {
          $going[] = $uid;
        } elseif ( 'maybe' === $st ) {
          $maybe[] = $uid;
        }
      }
      $out[] = array(
        'id'         => (string) ( $ev['id'] ?? '' ),
        'title'      => (string) ( $ev['title'] ?? '' ),
        'activity'   => (string) ( $ev['activity'] ?? '' ),
        'starts_at'  => (string) ( $ev['starts_at'] ?? '' ),
        'location'   => (string) ( $ev['location'] ?? '' ),
        'notes'      => (string) ( $ev['notes'] ?? '' ),
        'created_by' => (int) ( $ev['created_by'] ?? 0 ),
        'created_at' => (string) ( $ev['created_at'] ?? '' ),
        'going_ids'  => $going,
        'maybe_ids'  => $maybe,
        'going_count' => count( $going ),
        'maybe_count' => count( $maybe ),
      );
    }
    return $out;
  }

  /** Hydrated events as someone outside the party sees them: upcoming, without place, notes or names. */
  public static function outsider_events( array $events, int $viewer_id ): array {
    $out = array();
    foreach ( $events as $event ) {
      if ( ! self::is_upcoming( $event['starts_at'] ) ) {
        continue;
      }
      $event['location']   = '';
      $event['notes']      = '';
      $event['created_by'] = 0;
      $event['going_ids']  = array_values( array_intersect( $event['going_ids'], array( $viewer_id ) ) );
      $event['maybe_ids']  = array_values( array_intersect( $event['maybe_ids'], array( $viewer_id ) ) );
      $out[]               = $event;
    }
    return $out;
  }

  /** An event with no readable date is still to be decided. Times without a zone are site time. */
  private static function is_upcoming( string $starts_at ): bool {
    $has_date = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}/', trim( $starts_at ) );
    if ( ! $has_date ) {
      return true;
    }
    try {
      $starts = new DateTimeImmutable( trim( $starts_at ), wp_timezone() );
    } catch ( Exception $e ) {
      return true;
    }
    return $starts->getTimestamp() >= time() - self::EVENT_GRACE;
  }

  public static function hydrate_matches( array $matches ): array {
    $out = array();
    foreach ( $matches as $m ) {
      $winner_id = (int) ( $m['winner_id'] ?? 0 );
      $mvp_id    = (int) ( $m['mvp_id'] ?? 0 );
      $winner    = $winner_id > 0 ? get_userdata( $winner_id ) : false;
      $mvp       = $mvp_id > 0 ? get_userdata( $mvp_id ) : false;
      $out[]     = array(
        'id'          => (string) ( $m['id'] ?? '' ),
        'game'        => (string) ( $m['game'] ?? '' ),
        'event_id'    => (string) ( $m['event_id'] ?? '' ),
        'player_ids'  => array_values( array_map( 'intval', is_array( $m['player_ids'] ?? null ) ? $m['player_ids'] : array() ) ),
        'winner_id'   => $winner_id,
        'winner_name' => $winner ? Xophz_Compass_Xp_Public_Name::for_user( $winner ) : '',
        'mvp_id'      => $mvp_id,
        'mvp_name'    => $mvp ? Xophz_Compass_Xp_Public_Name::for_user( $mvp ) : '',
        'loadouts'    => is_array( $m['loadouts'] ?? null ) ? $m['loadouts'] : array(),
        'notes'       => (string) ( $m['notes'] ?? '' ),
        'played_at'   => (string) ( $m['played_at'] ?? '' ),
      );
    }
    return $out;
  }

  public static function compute_standings( array $hydrated_members, array $matches ): array {
    $stats = array();
    foreach ( $hydrated_members as $member ) {
      $uid           = (int) ( $member['user_id'] ?? 0 );
      $stats[ $uid ] = array(
        'user_id'        => $uid,
        'name'           => (string) ( $member['name'] ?? 'Unknown' ),
        'avatar'         => (string) ( $member['avatar'] ?? '' ),
        'role'           => (string) ( $member['role'] ?? 'Builder' ),
        'matches_played' => 0,
        'wins'           => 0,
        'mvps'           => 0,
        'win_rate'       => 0,
        'streak'         => 0,
      );
    }

    // Matches are stored newest-first; iterate oldest-first to compute current win streaks accurately
    $chronological = array_reverse( $matches );
    foreach ( $chronological as $m ) {
      $winner_id  = (int) ( $m['winner_id'] ?? 0 );
      $mvp_id     = (int) ( $m['mvp_id'] ?? 0 );
      $player_ids = is_array( $m['player_ids'] ?? null ) ? $m['player_ids'] : array();

      foreach ( $player_ids as $raw_pid ) {
        $pid = (int) $raw_pid;
        if ( ! isset( $stats[ $pid ] ) ) {
          continue;
        }
        $stats[ $pid ]['matches_played']++;
        if ( $pid === $winner_id ) {
          $stats[ $pid ]['wins']++;
          $stats[ $pid ]['streak']++;
        } else {
          $stats[ $pid ]['streak'] = 0;
        }
        if ( $pid === $mvp_id ) {
          $stats[ $pid ]['mvps']++;
        }
      }
    }

    foreach ( $stats as &$row ) {
      $played          = $row['matches_played'];
      $row['win_rate'] = $played > 0 ? (int) round( ( $row['wins'] / $played ) * 100 ) : 0;
    }
    unset( $row );

    $list = array_values( $stats );
    usort( $list, function ( $a, $b ) {
      if ( $b['wins'] !== $a['wins'] ) {
        return $b['wins'] - $a['wins'];
      }
      if ( $b['win_rate'] !== $a['win_rate'] ) {
        return $b['win_rate'] - $a['win_rate'];
      }
      return $b['matches_played'] - $a['matches_played'];
    } );

    return $list;
  }
}
