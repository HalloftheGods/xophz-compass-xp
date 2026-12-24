<?php

/**
 * Storage and domain computation layer for Hall of the Gods Sprints.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Sprints_Store {

  const WEEKLY_AP_CAP = 100;

  public static function uuid(): string {
    if ( function_exists( 'wp_generate_uuid4' ) ) {
      return wp_generate_uuid4();
    }
    $bytes    = random_bytes( 16 );
    $bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
    $bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
    return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
  }

  public static function generate_invite_code(): string {
    return strtoupper( substr( bin2hex( random_bytes( 6 ) ), 0, 8 ) );
  }

  public static function sanitize_ui_mode( string $mode ): string {
    return $mode === 'executive' ? 'executive' : 'tactical';
  }

  public static function sanitize_billing_type( string $type ): string {
    $allowed = array( 'none', 'fixed', 'hourly' );
    return in_array( $type, $allowed, true ) ? $type : 'none';
  }

  public static function sanitize_sprint_status( string $status ): string {
    $allowed = array( 'draft', 'active', 'cleared', 'archived' );
    return in_array( $status, $allowed, true ) ? $status : 'active';
  }

  public static function sanitize_member_role( string $role ): string {
    $allowed = array( 'lead', 'member', 'client_guest' );
    return in_array( $role, $allowed, true ) ? $role : 'member';
  }

  public static function sanitize_quest_status( string $status ): string {
    $allowed = array( 'open', 'in_progress', 'submitted', 'verified', 'withdrawn' );
    return in_array( $status, $allowed, true ) ? $status : 'open';
  }

  public static function sanitize_ledger_type( string $type ): string {
    $allowed = array( 'client_payment', 'expense', 'party_payout' );
    return in_array( $type, $allowed, true ) ? $type : 'expense';
  }

  public static function sanitize_ledger_status( string $status ): string {
    $allowed = array( 'pending', 'paid', 'reimbursed' );
    return in_array( $status, $allowed, true ) ? $status : 'pending';
  }

  /** Entries still waiting for the other side are left out and summed in unconfirmed_cents. */
  public static function compute_ledger_summary( array $entries, int $budget_cents ): array {
    $gross_revenue     = 0;
    $total_expenses    = 0;
    $billable_expenses = 0;
    $party_payouts     = 0;
    $unconfirmed       = 0;

    foreach ( $entries as $entry ) {
      $amount = (int) ( $entry['amount_cents'] ?? 0 );
      $type   = (string) ( $entry['entry_type'] ?? '' );
      $status = (string) ( $entry['status'] ?? 'pending' );

      if ( 'awaiting' === ( $entry['confirmation'] ?? 'legacy' ) ) {
        $unconfirmed += $amount;
        continue;
      }

      if ( $type === 'client_payment' && $status === 'paid' ) {
        $gross_revenue += $amount;
      } elseif ( $type === 'expense' ) {
        $total_expenses += $amount;
        if ( ! empty( $entry['billable_to_client'] ) ) {
          $billable_expenses += $amount;
        }
      } elseif ( $type === 'party_payout' ) {
        $party_payouts += $amount;
      }
    }

    $net_profit     = $gross_revenue - $total_expenses - $party_payouts;
    $funded_percent = $budget_cents > 0
      ? max( 0, min( 100, (int) round( ( $gross_revenue / $budget_cents ) * 100 ) ) )
      : 0;

    return array(
      'budget_cents'            => $budget_cents,
      'gross_revenue_cents'     => $gross_revenue,
      'total_expenses_cents'    => $total_expenses,
      'billable_expenses_cents' => $billable_expenses,
      'party_payouts_cents'     => $party_payouts,
      'net_profit_cents'        => $net_profit,
      'funded_percent'          => $funded_percent,
      'unconfirmed_cents'       => $unconfirmed,
    );
  }

  public static function get_user_weekly_ap( int $user_id ): int {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();

    $assigned_open_ap = (int) $wpdb->get_var(
      $wpdb->prepare(
        "SELECT COALESCE(SUM(q.ap_cost), 0)
         FROM {$t['quests']} q
         INNER JOIN {$t['sprints']} s ON s.id = q.sprint_id
         WHERE q.assignee_id = %d
           AND q.status IN ('open', 'in_progress', 'submitted')
           AND s.status IN ('draft', 'active')",
        $user_id
      )
    );

    $ledger_ap = 0;
    if ( class_exists( 'Xophz_Compass_Xp_Ledger' ) ) {
      $ledger_ap = (int) round( Xophz_Compass_Xp_Ledger::get_user_ap_in_window( $user_id, 7 * DAY_IN_SECONDS ) );
    }

    return $assigned_open_ap + $ledger_ap;
  }

  public static function ensure_personal_realm( int $user_id ): array {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();

    $existing = $wpdb->get_row(
      $wpdb->prepare( "SELECT * FROM {$t['realms']} WHERE owner_id = %d ORDER BY created_at ASC LIMIT 1", $user_id ),
      ARRAY_A
    );
    if ( is_array( $existing ) ) {
      return self::format_realm( $existing );
    }

    $user = get_userdata( $user_id );
    $name = $user
      ? Xophz_Compass_Xp_Public_Name::for_user( $user ) . ' Realm'
      : 'Personal Realm';

    return self::create_realm(
      array(
        'name'     => $name,
        'ui_mode'  => 'tactical',
        'owner_id' => $user_id,
      )
    );
  }

  public static function list_realms( int $user_id ): array {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();

    $rows = $wpdb->get_results(
      $wpdb->prepare(
        "SELECT DISTINCT r.*
         FROM {$t['realms']} r
         LEFT JOIN {$t['sprints']} s ON s.realm_id = r.id
         LEFT JOIN {$t['sprint_members']} m ON m.sprint_id = s.id
         WHERE r.owner_id = %d OR m.user_id = %d
         ORDER BY r.created_at ASC",
        $user_id,
        $user_id
      ),
      ARRAY_A
    );

    if ( empty( $rows ) ) {
      return array( self::ensure_personal_realm( $user_id ) );
    }

    return array_map( array( __CLASS__, 'format_realm' ), $rows );
  }

  public static function get_realm( string $realm_id ): ?array {
    global $wpdb;
    $t   = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['realms']} WHERE id = %s", $realm_id ), ARRAY_A );
    return is_array( $row ) ? self::format_realm( $row ) : null;
  }

  public static function create_realm( array $input ): array {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();

    $id       = self::uuid();
    $name     = sanitize_text_field( (string) ( $input['name'] ?? 'New Realm' ) );
    $base     = sanitize_title( (string) ( $input['slug'] ?? $name ) );
    $slug     = ( $base !== '' ? $base : 'realm' ) . '-' . substr( $id, 0, 6 );
    $ui_mode  = self::sanitize_ui_mode( (string) ( $input['ui_mode'] ?? 'tactical' ) );
    $owner_id = (int) ( $input['owner_id'] ?? get_current_user_id() );
    $domain   = isset( $input['custom_domain'] ) ? sanitize_text_field( (string) $input['custom_domain'] ) : null;

    $wpdb->insert(
      $t['realms'],
      array(
        'id'            => $id,
        'name'          => $name,
        'slug'          => $slug,
        'ui_mode'       => $ui_mode,
        'custom_domain' => $domain ?: null,
        'owner_id'      => $owner_id,
        'created_at'    => current_time( 'mysql' ),
      ),
      array( '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
    );

    return self::get_realm( $id ) ?? array();
  }

  public static function update_realm( string $realm_id, array $patch ): ?array {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();

    $data    = array();
    $formats = array();
    if ( isset( $patch['name'] ) ) {
      $data['name'] = sanitize_text_field( (string) $patch['name'] );
      $formats[]    = '%s';
    }
    if ( isset( $patch['ui_mode'] ) ) {
      $data['ui_mode'] = self::sanitize_ui_mode( (string) $patch['ui_mode'] );
      $formats[]       = '%s';
    }
    if ( array_key_exists( 'custom_domain', $patch ) ) {
      $data['custom_domain'] = sanitize_text_field( (string) $patch['custom_domain'] ) ?: null;
      $formats[]             = '%s';
    }

    if ( ! empty( $data ) ) {
      $wpdb->update( $t['realms'], $data, array( 'id' => $realm_id ), $formats, array( '%s' ) );
    }

    return self::get_realm( $realm_id );
  }

  /**
   * Blueprints the viewer may see, newest first: those in Realms they own, plus public ones. With a
   * Realm they own, that Realm's plus public ones; with any other Realm, only its public ones.
   */
  public static function list_blueprints( ?string $realm_id, int $viewer_id ): array {
    global $wpdb;
    $t      = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $select = "SELECT b.* FROM {$t['blueprints']} b LEFT JOIN {$t['realms']} r ON r.id = b.realm_id";
    $order  = 'ORDER BY b.created_at DESC';
    $realm  = $realm_id ? self::get_realm( $realm_id ) : null;
    $owned  = $realm && (int) $realm['owner_id'] === $viewer_id;

    if ( ! $realm_id ) {
      $sql = $wpdb->prepare( "{$select} WHERE r.owner_id = %d OR b.is_public_marketplace = 1 {$order}", $viewer_id );
    } elseif ( $owned ) {
      $sql = $wpdb->prepare( "{$select} WHERE b.realm_id = %s OR b.is_public_marketplace = 1 {$order}", $realm_id );
    } else {
      $sql = $wpdb->prepare( "{$select} WHERE b.realm_id = %s AND b.is_public_marketplace = 1 {$order}", $realm_id );
    }
    $rows = $wpdb->get_results( $sql, ARRAY_A );

    return array_map( array( __CLASS__, 'format_blueprint' ), is_array( $rows ) ? $rows : array() );
  }

  /** A blueprint the user may start a Sprint from: public, or in a Realm they own. Otherwise null. */
  public static function get_blueprint_for( string $id, int $user_id ): ?array {
    $blueprint = $id !== '' ? self::get_blueprint( $id ) : null;
    if ( ! $blueprint || $blueprint['is_public_marketplace'] ) {
      return $blueprint;
    }
    $realm = self::get_realm( $blueprint['realm_id'] );
    return $realm && (int) $realm['owner_id'] === $user_id ? $blueprint : null;
  }

  public static function get_blueprint( string $id ): ?array {
    global $wpdb;
    $t   = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['blueprints']} WHERE id = %s", $id ), ARRAY_A );
    return is_array( $row ) ? self::format_blueprint( $row ) : null;
  }

  public static function create_blueprint( array $input ): array {
    global $wpdb;
    $t  = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $id = self::uuid();

    $template_json = is_string( $input['template_json'] ?? null )
      ? $input['template_json']
      : wp_json_encode( $input['template'] ?? array( 'quests' => array() ) );

    $wpdb->insert(
      $t['blueprints'],
      array(
        'id'                      => $id,
        'realm_id'                => (string) $input['realm_id'],
        'title'                   => sanitize_text_field( (string) ( $input['title'] ?? 'SOP Blueprint' ) ),
        'description'             => sanitize_textarea_field( (string) ( $input['description'] ?? '' ) ),
        'default_duration_days'   => max( 1, (int) ( $input['default_duration_days'] ?? 30 ) ),
        'suggested_price_cents'   => max( 0, (int) ( $input['suggested_price_cents'] ?? 0 ) ),
        'is_public_marketplace'   => ! empty( $input['is_public_marketplace'] ) ? 1 : 0,
        'marketplace_price_cents' => max( 0, (int) ( $input['marketplace_price_cents'] ?? 0 ) ),
        'template_json'           => $template_json,
        'created_at'              => current_time( 'mysql' ),
      ),
      array( '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s' )
    );

    return self::get_blueprint( $id ) ?? array();
  }

  public static function list_sprints_for_user( int $user_id, ?string $realm_id = null ): array {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();

    $where  = '(r.owner_id = %d OR m.user_id = %d)';
    $params = array( $user_id, $user_id );
    if ( $realm_id ) {
      $where   .= ' AND s.realm_id = %s';
      $params[] = $realm_id;
    }

    $sql  = "SELECT DISTINCT s.*
             FROM {$t['sprints']} s
             INNER JOIN {$t['realms']} r ON r.id = s.realm_id
             LEFT JOIN {$t['sprint_members']} m ON m.sprint_id = s.id
             WHERE {$where}
             ORDER BY s.created_at DESC";
    $rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A );

    $result = array();
    foreach ( is_array( $rows ) ? $rows : array() as $row ) {
      $hydrated = self::hydrate_sprint( $row, $user_id );
      if ( $hydrated ) {
        $result[] = $hydrated;
      }
    }
    return $result;
  }

  public static function get_sprint_row( string $sprint_id ): ?array {
    global $wpdb;
    $t   = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['sprints']} WHERE id = %s", $sprint_id ), ARRAY_A );
    return is_array( $row ) ? $row : null;
  }

  public static function get_sprint_by_invite_code( string $code ): ?array {
    global $wpdb;
    $t   = Xophz_Compass_Xp_Sprints_Schema::table_names();
    $row = $wpdb->get_row(
      $wpdb->prepare( "SELECT * FROM {$t['sprints']} WHERE invite_code = %s", strtoupper( trim( $code ) ) ),
      ARRAY_A
    );
    return is_array( $row ) ? $row : null;
  }

  public static function hydrate_sprint( array $row, int $viewer_id ): ?array {
    global $wpdb;
    $t = Xophz_Compass_Xp_Sprints_Schema::table_names();

    $sprint_id = (string) $row['id'];
    $realm     = self::get_realm( (string) $row['realm_id'] );

    $member_rows = $wpdb->get_results(
      $wpdb->prepare( "SELECT * FROM {$t['sprint_members']} WHERE sprint_id = %s ORDER BY joined_at ASC", $sprint_id ),
      ARRAY_A
    );

    $members          = array();
    $viewer_role      = null;
    $is_realm_owner   = $realm && (int) $realm['owner_id'] === $viewer_id;

    foreach ( is_array( $member_rows ) ? $member_rows : array() as $m ) {
      $uid = (int) $m['user_id'];
      if ( $uid === $viewer_id ) {
        $viewer_role = (string) $m['role'];
      }
      $members[] = self::format_member( $m );
    }

    // Callers gate on membership first; a stranger who still reaches here is shown as a guest.
    $resolved_role = $viewer_role
      ?? ( $is_realm_owner ? 'lead' : ( current_user_can( 'manage_options' ) ? Xophz_Compass_Xp_Sprints_Access::admin_role( $row ) : 'client_guest' ) );

    $standing    = Xophz_Compass_Xp_Sprints_Access::seat_standing( $row, $viewer_id );
    $is_finished = Xophz_Compass_Xp_Pacts_Chronicle::is_finished( $row );

    $quest_rows = $wpdb->get_results(
      $wpdb->prepare( "SELECT * FROM {$t['quests']} WHERE sprint_id = %s ORDER BY sort_order ASC, created_at ASC", $sprint_id ),
      ARRAY_A
    );

    $quests      = array();
    $vault_items = array();
    $xp_total    = 0;
    $xp_earned   = 0;
    $verified    = 0;
    $counted     = 0;

    foreach ( is_array( $quest_rows ) ? $quest_rows : array() as $q ) {
      $formatted = self::format_quest( $q, $viewer_id, $resolved_role, $is_finished );
      $quests[]  = $formatted;
      if ( 'withdrawn' === $formatted['status'] ) {
        continue;
      }
      $counted++;
      $xp_total += $formatted['xp_value'];
      if ( $formatted['status'] === 'verified' ) {
        $xp_earned += $formatted['self_accepted'] ? 0 : $formatted['xp_value'];
        $verified++;
      }
      if ( $formatted['vault_asset_url'] !== '' ) {
        $vault_items[] = array(
          'quest_id'    => $formatted['id'],
          'quest_title' => $formatted['title'],
          'url'         => $formatted['vault_asset_url'],
          'status'      => $formatted['status'],
          'assignee_id' => $formatted['assignee_id'],
        );
      }
    }

    $can_view_ledger = $is_realm_owner
      || $viewer_role === 'lead'
      || $viewer_role === 'client_guest'
      || 'party' === $standing
      || current_user_can( 'manage_options' );

    $ledger_entries = array();
    $ledger_summary = null;

    if ( $can_view_ledger ) {
      $ledger_rows = $wpdb->get_results(
        $wpdb->prepare( "SELECT * FROM {$t['sprint_ledger']} WHERE sprint_id = %s ORDER BY created_at DESC", $sprint_id ),
        ARRAY_A
      );
      $ledger_rows = is_array( $ledger_rows ) ? $ledger_rows : array();
      $keeps_it    = ! $is_finished && ( 'party' === $standing || in_array( $resolved_role, Xophz_Compass_Xp_Sprints_Access::LEDGER_ROLES, true ) );
      $reversed    = array_column( $ledger_rows, 'reverses_id' );
      foreach ( $ledger_rows as $le ) {
        $ledger_entries[] = array(
          'can_confirm' => $keeps_it && Xophz_Compass_Xp_Sprints_Access::can_confirm_entry( $le, $viewer_id, $resolved_role, $standing ),
          'can_reverse' => $keeps_it && '' === $le['reverses_id'] && ! in_array( $le['id'], $reversed, true ),
        ) + self::format_ledger_entry( $le );
      }
      $ledger_summary = self::compute_ledger_summary( $ledger_entries, (int) $row['budget_cents'] );
    }

    $checkin_rows = $wpdb->get_results(
      $wpdb->prepare( "SELECT * FROM {$t['sprint_checkins']} WHERE sprint_id = %s ORDER BY created_at DESC LIMIT 20", $sprint_id ),
      ARRAY_A
    );
    $checkins = array_map( array( __CLASS__, 'format_checkin' ), is_array( $checkin_rows ) ? $checkin_rows : array() );

    $progress_percent = $counted > 0
      ? (int) round( ( $verified / $counted ) * 100 )
      : 0;

    return array(
      'id'               => $sprint_id,
      'realm_id'         => (string) $row['realm_id'],
      'realm'            => $realm,
      'blueprint_id'     => $row['blueprint_id'] ?: null,
      'title'            => (string) $row['title'],
      'status'           => (string) $row['status'],
      'target_date'      => (string) $row['target_date'],
      'checkin_cadence'  => (string) ( $row['checkin_cadence'] ?? 'Daily' ),
      'billing_type'     => (string) $row['billing_type'],
      'budget_cents'     => $can_view_ledger ? (int) $row['budget_cents'] : 0,
      'deposit_percent'  => (int) $row['deposit_percent'],
      'client_signed_at' => $row['client_signed_at'] ?: null,
      'invite_code'      => $resolved_role === 'lead' ? (string) $row['invite_code'] : '',
      'qb_deal_id'       => (int) ( $row['qb_deal_id'] ?? 0 ),
      'qb_contact_id'    => (int) ( $row['qb_contact_id'] ?? 0 ),
      'party_id'         => (int) ( $row['party_id'] ?? 0 ),
      'created_at'       => (string) $row['created_at'],
      'can_view_ledger'  => $can_view_ledger,
      'viewer_role'      => $resolved_role,
      'xp_earned'        => $xp_earned,
      'xp_total'         => $xp_total,
      'quests_verified'  => $verified,
      'quests_total'     => $counted,
      'progress_percent' => $progress_percent,
      'members'          => $members,
      'quests'           => $quests,
      'vault'            => $vault_items,
      'ledger'           => $ledger_entries,
      'ledger_summary'   => $ledger_summary,
      'checkins'         => $checkins,
    );
  }

  private static function format_realm( array $row ): array {
    return array(
      'id'                => (string) $row['id'],
      'name'              => (string) $row['name'],
      'slug'              => (string) $row['slug'],
      'ui_mode'           => self::sanitize_ui_mode( (string) ( $row['ui_mode'] ?? 'tactical' ) ),
      'custom_domain'     => $row['custom_domain'] ?: null,
      'stripe_account_id' => $row['stripe_account_id'] ?: null,
      'owner_id'          => (int) $row['owner_id'],
      'created_at'        => (string) $row['created_at'],
    );
  }

  private static function format_blueprint( array $row ): array {
    $decoded = json_decode( (string) ( $row['template_json'] ?? '{}' ), true );
    return array(
      'id'                      => (string) $row['id'],
      'realm_id'                => (string) $row['realm_id'],
      'title'                   => (string) $row['title'],
      'description'             => (string) ( $row['description'] ?? '' ),
      'default_duration_days'   => (int) $row['default_duration_days'],
      'suggested_price_cents'   => (int) $row['suggested_price_cents'],
      'is_public_marketplace'   => ! empty( $row['is_public_marketplace'] ),
      'marketplace_price_cents' => (int) $row['marketplace_price_cents'],
      'template'                => is_array( $decoded ) ? $decoded : array( 'quests' => array() ),
      'created_at'              => (string) $row['created_at'],
    );
  }

  public static function public_name( int $user_id ): string {
    $user = get_userdata( $user_id );
    return $user ? Xophz_Compass_Xp_Public_Name::for_user( $user ) : 'Member #' . $user_id;
  }

  private static function format_member( array $row ): array {
    $uid      = (int) $row['user_id'];
    $name     = self::public_name( $uid );
    $initials = strtoupper( substr( preg_replace( '/[^A-Za-z0-9]/', '', $name ), 0, 2 ) ?: 'MG' );
    $ap_used  = self::get_user_weekly_ap( $uid );

    return array(
      'user_id'              => $uid,
      'name'                 => $name,
      'initials'             => $initials,
      'avatar_url'           => function_exists( 'get_avatar_url' ) ? (string) get_avatar_url( $uid, array( 'size' => 64 ) ) : '',
      'role'                 => (string) $row['role'],
      'payout_split_percent' => (int) $row['payout_split_percent'],
      'ap_used'              => $ap_used,
      'ap_cap'               => self::WEEKLY_AP_CAP,
      'is_overloaded'        => $ap_used > self::WEEKLY_AP_CAP,
      'joined_at'            => (string) $row['joined_at'],
    );
  }

  private static function format_quest( array $row, int $viewer_id, string $viewer_role, bool $is_finished ): array {
    return array(
      'id'                      => (string) $row['id'],
      'sprint_id'               => (string) $row['sprint_id'],
      'assignee_id'             => (int) ( $row['assignee_id'] ?? 0 ),
      'promise_id'              => (string) $row['promise_id'],
      'accepter_id'             => (int) $row['accepter_id'],
      'title'                   => (string) $row['title'],
      'size'                    => (string) ( $row['size'] ?? '' ),
      'xp_value'                => (int) $row['xp_value'],
      'ap_cost'                 => (int) $row['ap_cost'],
      'status'                  => (string) $row['status'],
      'triggers_payout_percent' => (int) $row['triggers_payout_percent'],
      'vault_asset_url'         => (string) ( $row['vault_asset_url'] ?? '' ),
      'submitted_by'            => (int) $row['submitted_by'],
      'accepted_by'             => (int) $row['accepted_by'],
      'sent_back_reason'        => (string) $row['sent_back_reason'],
      'self_accepted'           => Xophz_Compass_Xp_Sprints_Access::is_self_accepted( $row ),
      'can'                     => $is_finished ? array_fill_keys( array( 'submit', 'accept', 'send_back' ), false ) : Xophz_Compass_Xp_Sprints_Access::quest_actions( $row, $viewer_id, $viewer_role ),
      'due_date'                => $row['due_date'] ?: null,
      'sort_order'              => (int) ( $row['sort_order'] ?? 0 ),
    );
  }

  private static function format_ledger_entry( array $row ): array {
    $created_by = (int) $row['created_by'];
    return array(
      'id'                 => (string) $row['id'],
      'sprint_id'          => (string) $row['sprint_id'],
      'entry_type'         => (string) $row['entry_type'],
      'description'        => (string) $row['description'],
      'amount_cents'       => (int) $row['amount_cents'],
      'billable_to_client' => ! empty( $row['billable_to_client'] ),
      'stripe_payment_id'  => $row['stripe_payment_id'] ?: null,
      'status'             => (string) $row['status'],
      'created_by'         => $created_by,
      'author'             => $created_by > 0 ? self::public_name( $created_by ) : '',
      'confirmation'       => (string) $row['confirmation'],
      'confirmed_by'       => (int) $row['confirmed_by'],
      'reverses_id'        => (string) $row['reverses_id'],
      'created_at'         => (string) $row['created_at'],
    );
  }

  private static function format_checkin( array $row ): array {
    $uid = (int) $row['user_id'];
    return array(
      'id'         => (string) $row['id'],
      'sprint_id'  => (string) $row['sprint_id'],
      'user_id'    => $uid,
      'author'     => self::public_name( $uid ),
      'note'       => (string) $row['note'],
      'xp_awarded' => (int) $row['xp_awarded'],
      'created_at' => (string) $row['created_at'],
    );
  }
}
