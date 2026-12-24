<?php

/**
 * What a party and its Sprint share: one home for milestones, and progress over both.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/parties
 */

class Xophz_Compass_Xp_Party_Sprint_Link {

  /** Set once dedupe_existing has finished on this site. */
  const OPTION_DEDUPED = 'hog_milestone_dedupe_done';

  /**
   * Remove a party's unfinished milestones that a Sprint now holds as Quests, by exact title.
   * Finished ones stay, since they may have paid XP.
   *
   * @return int How many were removed.
   */
  public static function drop_duplicate_milestones( int $party_id, array $quest_titles ): int {
    $stored     = get_post_meta( $party_id, Xophz_Compass_Xp_Parties::META_MILESTONES, true );
    $milestones = is_array( $stored ) ? $stored : array();
    $titles     = array_map( 'trim', $quest_titles );
    $kept       = array_values( array_filter( $milestones, function ( $ms ) use ( $titles ) {
      return ! empty( $ms['completed'] ) || ! in_array( trim( (string) ( $ms['title'] ?? '' ) ), $titles, true );
    } ) );

    $removed = count( $milestones ) - count( $kept );
    if ( $removed > 0 ) {
      update_post_meta( $party_id, Xophz_Compass_Xp_Parties::META_MILESTONES, $kept );
    }
    return $removed;
  }

  /** Once per site: the same for parties linked to a Sprint before this. Runs before post types exist. */
  public static function dedupe_existing(): void {
    if ( get_option( self::OPTION_DEDUPED ) ) {
      return;
    }
    global $wpdb;
    $t    = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $rows = $wpdb->get_results(
      "SELECT s.party_id, q.title FROM {$t['sprints']} s JOIN {$t['quests']} q ON q.sprint_id = s.id
       WHERE s.party_id > 0 AND s.status <> 'archived'"
    );
    if ( '' !== $wpdb->last_error ) {
      return;
    }

    $titles = array();
    foreach ( $rows as $row ) {
      $titles[ (int) $row->party_id ][] = (string) $row->title;
    }
    foreach ( $titles as $party_id => $quest_titles ) {
      self::drop_duplicate_milestones( $party_id, $quest_titles );
    }
    update_option( self::OPTION_DEDUPED, gmdate( 'c' ), true );
  }

  /** One party's entry from linked_sprints, or null when it has no Sprint. */
  public static function linked_sprint_summary( int $party_id, int $viewer_id ): ?array {
    return self::linked_sprints( array( $party_id ), $viewer_id )[ $party_id ] ?? null;
  }

  /**
   * Each party's newest Sprint that is not archived or still being agreed, keyed by party id, read in one query. `id` is
   * '' for a viewer who cannot open the Sprint, by the rules of Sprints_Access::viewer_role.
   *
   * @return array<int, array{id:string, title:string, quests_verified:int, quests_total:int, progress_percent:int}>
   */
  public static function linked_sprints( array $party_ids, int $viewer_id ): array {
    $ids = array_values( array_filter( array_map( 'intval', $party_ids ) ) );
    if ( empty( $ids ) ) {
      return array();
    }

    global $wpdb;
    $t     = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
    $rows  = $wpdb->get_results(
      $wpdb->prepare(
        "SELECT s.id, s.party_id, s.title, r.owner_id, m.role,
           ( SELECT COUNT(*) FROM {$t['quests']} q WHERE q.sprint_id = s.id AND q.status <> 'withdrawn' ) AS total,
           ( SELECT COUNT(*) FROM {$t['quests']} q WHERE q.sprint_id = s.id AND q.status = 'verified' ) AS verified
         FROM {$t['sprints']} s
         LEFT JOIN {$t['realms']} r ON r.id = s.realm_id
         LEFT JOIN {$t['sprint_members']} m ON m.sprint_id = s.id AND m.user_id = %d
         WHERE s.party_id IN ({$marks}) AND s.status NOT IN ('archived', 'draft', 'offered')
         ORDER BY s.created_at DESC, s.id DESC",
        array_merge( array( $viewer_id ), $ids )
      )
    );

    $is_admin = $viewer_id > 0 && user_can( $viewer_id, 'manage_options' );
    $links    = array();
    foreach ( is_array( $rows ) ? $rows : array() as $row ) {
      $party_id = (int) $row->party_id;
      if ( isset( $links[ $party_id ] ) ) {
        continue;
      }
      $is_on_roster   = in_array( $row->role, Xophz_Compass_Xp_Sprints_Access::ROLES, true );
      $is_realm_owner = $viewer_id > 0 && (int) $row->owner_id === $viewer_id;
      $can_open       = $is_on_roster || $is_realm_owner || $is_admin;

      $links[ $party_id ] = array(
        'id'               => $can_open ? (string) $row->id : '',
        'title'            => (string) $row->title,
        'quests_verified'  => (int) $row->verified,
        'quests_total'     => (int) $row->total,
        'progress_percent' => self::percent( (int) $row->verified, (int) $row->total ),
      );
    }
    return $links;
  }

  /** A party's progress over its own milestones and its Sprint's Quests together. */
  public static function combined_progress( array $milestones, ?array $link ): int {
    $done = count( array_filter( $milestones, function ( $ms ) {
      return ! empty( $ms['completed'] );
    } ) );
    return self::percent( $done + ( $link['quests_verified'] ?? 0 ), count( $milestones ) + ( $link['quests_total'] ?? 0 ) );
  }

  private static function percent( int $done, int $total ): int {
    return $total > 0 ? (int) round( ( $done / $total ) * 100 ) : 0;
  }
}
