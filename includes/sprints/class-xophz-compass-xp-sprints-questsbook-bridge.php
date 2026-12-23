<?php

/**
 * Optional hook-based bridge between HOG Sprints and Questsbook CRM (xophz-compass-quests).
 * Stays completely inert when xophz-compass-quests is not active.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/sprints
 */

class Xophz_Compass_Xp_Sprints_Questsbook_Bridge {

  private $plugin_name;
  private $version;

  public $action_hooks = array(
    'xophz_hog_sprint_created' => array( 'on_sprint_created', 10, 2 ),
    'xophz_hog_quest_verified' => array( 'on_quest_verified', 10, 3 ),
    'xophz_hog_sprint_signed'  => array( 'on_sprint_signed', 10, 2 ),
  );

  public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  public static function is_active(): bool {
    return class_exists( 'Xophz_Compass_Quests_Schema' );
  }

  public static function list_crm_context( int $limit = 50 ): array {
    if ( ! self::is_active() ) {
      return array(
        'enabled'  => false,
        'contacts' => array(),
        'deals'    => array(),
      );
    }

    global $wpdb;
    $contacts_table = $wpdb->prefix . 'xophz_qb_contacts';
    $deals_table    = $wpdb->prefix . 'xophz_qb_deals';

    $contacts = $wpdb->get_results(
      $wpdb->prepare(
        "SELECT id, wp_user_id, first_name, last_name, email, company, lead_status
         FROM {$contacts_table}
         ORDER BY updated_at DESC
         LIMIT %d",
        $limit
      ),
      ARRAY_A
    );

    $deals = $wpdb->get_results(
      $wpdb->prepare(
        "SELECT id, title, contact_id, amount, stage
         FROM {$deals_table}
         ORDER BY updated_at DESC
         LIMIT %d",
        $limit
      ),
      ARRAY_A
    );

    return array(
      'enabled'  => true,
      'contacts' => is_array( $contacts ) ? $contacts : array(),
      'deals'    => is_array( $deals ) ? $deals : array(),
    );
  }

  public function on_sprint_created( array $sprint, int $user_id ): void {
    $contact_id = (int) ( $sprint['qb_contact_id'] ?? 0 );
    if ( $contact_id <= 0 || ! self::is_active() ) {
      return;
    }

    self::append_crm_log(
      $contact_id,
      'hog_sprint_created',
      sprintf( 'Sprint started: %s (Target: %s)', $sprint['title'], $sprint['target_date'] ),
      array(
        'sprint_id'  => $sprint['id'],
        'qb_deal_id' => (int) ( $sprint['qb_deal_id'] ?? 0 ),
      ),
      $user_id
    );
  }

  public function on_quest_verified( array $quest, array $sprint, int $user_id ): void {
    $contact_id = (int) ( $sprint['qb_contact_id'] ?? 0 );
    if ( $contact_id <= 0 || ! self::is_active() ) {
      return;
    }

    $how          = Xophz_Compass_Xp_Sprints_Access::is_self_accepted( $quest ) ? 'marked done' : 'verified';
    $vault_suffix = ! empty( $quest['vault_asset_url'] )
      ? ' | Vault: ' . $quest['vault_asset_url']
      : '';

    self::append_crm_log(
      $contact_id,
      'hog_quest_verified',
      sprintf( 'Milestone %s in %s: %s (+%d XP)%s', $how, $sprint['title'], $quest['title'], (int) ( $quest['xp_paid'] ?? $quest['xp_value'] ), $vault_suffix ),
      array(
        'sprint_id'       => $sprint['id'],
        'quest_id'        => $quest['id'],
        'vault_asset_url' => (string) ( $quest['vault_asset_url'] ?? '' ),
      ),
      $user_id
    );
  }

  public function on_sprint_signed( array $sprint, int $user_id ): void {
    $contact_id = (int) ( $sprint['qb_contact_id'] ?? 0 );
    if ( $contact_id <= 0 || ! self::is_active() ) {
      return;
    }

    self::append_crm_log(
      $contact_id,
      'hog_sprint_signed',
      sprintf( 'SOW accepted for Sprint: %s', $sprint['title'] ),
      array(
        'sprint_id'        => $sprint['id'],
        'client_signed_at' => (string) ( $sprint['client_signed_at'] ?? '' ),
      ),
      $user_id
    );
  }

  private static function append_crm_log(
    int $contact_id,
    string $action_type,
    string $description,
    array $meta,
    int $created_by
  ): void {
    global $wpdb;
    $logs_table = $wpdb->prefix . 'xophz_qb_logs';

    $wpdb->insert(
      $logs_table,
      array(
        'contact_id'  => $contact_id,
        'action_type' => $action_type,
        'description' => $description,
        'meta_data'   => wp_json_encode( $meta ),
        'created_by'  => $created_by,
        'created_at'  => current_time( 'mysql' ),
      ),
      array( '%d', '%s', '%s', '%s', '%d', '%s' )
    );
  }
}
