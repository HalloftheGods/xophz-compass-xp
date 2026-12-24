<?php

/**
 * Starting shapes for a Pact's first draft. A kit fills in the form and changes no rules.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/pacts
 */

class Xophz_Compass_Xp_Pacts_Kits {

  public static function all(): array {
    return array(
      array(
        'id'      => 'handshake',
        'label'   => 'Handshake',
        'blurb'   => 'One promise between two people. No money.',
        'prompts' => array( 'title' => 'What is this about?', 'what' => 'What will be done?', 'ending' => 'What happens if it falls through?' ),
        'shows'   => array( 'promises' ),
        'terms'   => array(
          'seats'    => array( array( 'id' => 's1', 'label' => 'Maker' ), array( 'id' => 's2', 'label' => 'Partner' ) ),
          'promises' => array( array( 'id' => 'p1', 'by' => 's1', 'to' => 's2', 'what' => '', 'size' => 'small' ) ),
        ),
      ),
      array(
        'id'      => 'client_project',
        'label'   => 'Client project',
        'blurb'   => 'Scope, promises, a budget and a target date.',
        'prompts' => array( 'title' => 'What is the project?', 'summary' => 'What is included, and what is not?', 'what' => 'What will be delivered?', 'ending' => 'How can either side stop early?' ),
        'shows'   => array( 'summary', 'promises', 'money', 'target_date', 'checkin_cadence' ),
        'terms'   => array(
          'seats'    => array( array( 'id' => 's1', 'label' => 'Maker' ), array( 'id' => 's2', 'label' => 'Client' ) ),
          'promises' => array( array( 'id' => 'p1', 'by' => 's1', 'to' => 's2', 'what' => '', 'size' => 'medium' ) ),
          'money'    => array( 'billing_type' => 'fixed', 'budget_cents' => 0, 'deposit_percent' => 50 ),
        ),
      ),
    );
  }

  public static function get( string $id ): ?array {
    foreach ( self::all() as $kit ) {
      if ( $kit['id'] === $id ) {
        return $kit;
      }
    }
    return null;
  }
}
