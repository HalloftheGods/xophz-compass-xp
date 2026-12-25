<?php

/**
 * The file that defines the core plugin class
 *
 * A class definition that includes attributes and functions used across both the
 * public-facing side of the site and the admin area.
 *
 * @link       https://youmeos.com
 * @since      1.0.0
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes
 */

/**
 * The core plugin class.
 *
 * This is used to define internationalization, admin-specific hooks, and
 * public-facing site hooks.
 *
 * Also maintains the unique identifier of this plugin as well as the current
 * version of the plugin.
 *
 * @since      1.0.0
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes
 * @author     Your Name
 */
if ( ! class_exists( 'Xophz_Compass_Plugin_Base' ) ) {
	$core_plugin_base = dirname( dirname( __DIR__ ) ) . '/xophz-compass/includes/core/class-compass-plugin-base.php';
	if ( file_exists( $core_plugin_base ) ) {
		require_once $core_plugin_base;
	}
}

class Xophz_Compass_Xp extends Xophz_Compass_Plugin_Base {

	/**
	 * The loader that's responsible for maintaining and registering all hooks that power
	 * the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      Xophz_Compass_Xp_Loader    $loader    Maintains and registers all hooks for the plugin.
	 */
	protected $loader;

	/**
	 * The unique identifier of this plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $plugin_name    The string used to uniquely identify this plugin.
	 */
	protected $plugin_name;

	/**
	 * The current version of the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $version    The current version of the plugin.
	 */
	protected string $version;

	/**
	 * Define the core functionality of the plugin.
	 *
	 * Set the plugin name and the plugin version that can be used throughout the plugin.
	 * Load the dependencies, define the locale, and set the hooks for the admin area and
	 * the public-facing side of the site.
	 *
	 * @since    1.0.0
	 */
	public function __construct( ?string $param1 = null, ?string $version = null, string $param3 = '' ) {
		if ( null === $param1 ) {
			$file = dirname( __DIR__ ) . '/xophz-compass-xp.php';
			$ver  = defined( 'XOPHZ_COMPASS_XP_VERSION' ) ? XOPHZ_COMPASS_XP_VERSION : '1.0.0';
			parent::__construct( $file, $ver, 'xophz-compass-xp' );
		} else {
			parent::__construct( $param1, $version ?? '1.0.0', $param3 );
		}
		$this->plugin_name = $this->text_domain;
		$this->loader = $this;
    $this->load_dependencies();
    $this->set_locale();
    $this->define_admin_hooks();
    $this->define_compass_hooks();
    $this->define_public_hooks();
	}

	/**
	 * Load the required dependencies for this plugin.
	 *
	 * Include the following files that make up the plugin:
	 *
	 * - Xophz_Compass_Xp_Loader. Orchestrates the hooks of the plugin.
	 * - Xophz_Compass_Xp_i18n. Defines internationalization functionality.
	 * - Xophz_Compass_Xp_Admin. Defines all hooks for the admin area.
	 * - Xophz_Compass_Xp_Public. Defines all hooks for the public side of the site.
	 *
	 * Create an instance of the loader which will be used to register the hooks
	 * with WordPress.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function load_dependencies() {
    /**
    * The class responsible for orchestrating the actions and filters of the
    * core plugin.
    */

    /**
    * The class responsible for defining internationalization functionality
    * of the plugin.
    */

    /**
    * The class responsible for defining all actions that occur in the admin area.
    */
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-registry.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-admin.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-achievements.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-abilities.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-accessories.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-players.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-logs.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-actions.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-goals.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-badges.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-key-grants.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-key-scopes.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-keys.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-bank.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/commerce/class-xophz-compass-xp-commerce-math.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/triggers/class-xophz-compass-xp-action-rules.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/ledger/class-xophz-compass-xp-ledger.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-xophz-compass-xp-settings.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/commerce/class-xophz-compass-xp-commerce-bridge.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/commerce/class-xophz-compass-xp-redemption.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/triggers/class-xophz-compass-xp-triggers.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/triggers/class-xophz-compass-xp-referrals.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/catalog/class-xophz-compass-xp-catalog-rules.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/catalog/class-xophz-compass-xp-catalog-rest.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/automation/class-xophz-compass-xp-system-actions.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/automation/class-xophz-compass-xp-goal-evaluator.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/automation/class-xophz-compass-xp-blueprint-catalog.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/automation/class-xophz-compass-xp-blueprints.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-xophz-compass-xp-subscriptions.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-xophz-compass-xp-doit.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-xophz-compass-xp-pro.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-xophz-compass-xp-pro-ai.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/family/class-xophz-compass-xp-family-rules.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/family/class-xophz-compass-xp-family-event-rules.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/family/class-xophz-compass-xp-family-record-rules.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/family/class-xophz-compass-xp-family-pro.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/family/class-xophz-compass-xp-family-schema.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/family/class-xophz-compass-xp-family-store.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/family/class-xophz-compass-xp-family-events.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/family/class-xophz-compass-xp-family-records.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/family/class-xophz-compass-xp-family-rest.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-xophz-compass-xp-town-hall.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-xophz-compass-xp-public-name.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-xophz-compass-xp-public-handle.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/leaderboard/class-xophz-compass-xp-leaderboard.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/parties/class-xophz-compass-xp-party-sessions.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/parties/class-xophz-compass-xp-party-sprint-link.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/parties/class-xophz-compass-xp-party-roster.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/parties/class-xophz-compass-xp-parties.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/sprints/class-xophz-compass-xp-sprints-schema.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/skills/class-xophz-compass-xp-skills-schema.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/skills/class-xophz-compass-xp-skills-rest.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/sprints/class-xophz-compass-xp-sprints-store.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/sprints/class-xophz-compass-xp-sprints-batch.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/sprints/class-xophz-compass-xp-hog-rewards.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/sprints/class-xophz-compass-xp-sprints-questsbook-bridge.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/sprints/class-xophz-compass-xp-sprints-access.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/sprints/class-xophz-compass-xp-sprints-invites.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/sprints/class-xophz-compass-xp-sprints-rest.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/sprints/class-xophz-compass-xp-sprints-realms-rest.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/sprints/class-xophz-compass-xp-sprints-quests-rest.php';
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/sprints/class-xophz-compass-xp-sprints-ledger-rest.php';
    foreach ( array( 'schema', 'chronicle', 'kits', 'terms', 'seats', 'seals', 'lifecycle', 'proofs', 'disputes', 'rules', 'view', 'needs', 'privacy', 'in-person', 'rest' ) as $pact_part ) {
      require_once plugin_dir_path( dirname( __FILE__ ) ) . "includes/pacts/class-xophz-compass-xp-pacts-{$pact_part}.php";
    }

    /**
    * The class responsible for defining all actions that occur in the public-facing
    * side of the site.
    */
    require_once plugin_dir_path( dirname( __FILE__ ) ) . 'public/class-xophz-compass-xp-public.php';

	}

	/**
	 * Define the locale for this plugin for internationalization.
	 *
	 * Uses the Xophz_Compass_Xp_i18n class in order to set the domain and to register the hook
	 * with WordPress.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function set_locale() {
		// Localization handled by Xophz_Compass_Plugin_Base on init priority 5
	}

	/**
	 * Register all of the hooks related to the admin area functionality
	 * of the plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function define_admin_hooks() {

    $plugin_admin = new Xophz_Compass_Xp_Admin( $this->get_xophz_compass_xp(), $this->get_version() );
    $this->define_class_hooks( $plugin_admin );
	}

  private function define_compass_hooks(){
    $this->define_class_hooks( 'Xophz_Compass_Xp_Registry' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Achievements' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Abilities' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Accessories' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Players' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Logs' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Actions' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Goals' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Badges' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Key_Grants' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Key_Scopes' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Keys' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Subscriptions' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Doit' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Pro' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Pro_AI' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Family_Schema' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Family_Rest' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Town_Hall' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Ledger' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Commerce_Bridge' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Redemption' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Triggers' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Referrals' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Catalog_Rest' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Blueprints' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Public_Name' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Public_Handle' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Leaderboard' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Parties' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Party_Roster' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Sprints_Schema' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Sprints_Questsbook_Bridge' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Sprints_Rest' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Sprints_Realms_Rest' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Sprints_Quests_Rest' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Sprints_Ledger_Rest' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Sprints_Invites' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Pacts_Schema' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Pacts_Rest' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Pacts_Privacy' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Pacts_In_Person' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Skills_Schema' );
    $this->define_class_hooks( 'Xophz_Compass_Xp_Skills_Rest' );
  } 

  public function define_class_hooks($class){
    if(is_string($class))
      $class = new $class($this->plugin_name, $this->version);

    $hook_props = [
        'action_hooks' => 'add_action',
        'filter_hooks' => 'add_filter'
    ];

    foreach ($hook_props as $prop => $loader_method) {
        if (isset($class->$prop) && is_array($class->$prop)) {
            foreach ($class->$prop as $hook_name => $hooks_data) {
                $registrations = [];
                
                if (is_string($hooks_data)) {
                    $registrations[] = [$hooks_data, 10, 1];
                } elseif (is_array($hooks_data)) {
                    // Check if it's a single registration with config: ['method', priority, args]
                    if (isset($hooks_data[0]) && is_string($hooks_data[0]) && isset($hooks_data[1]) && is_int($hooks_data[1])) {
                        $registrations[] = [
                            $hooks_data[0], 
                            $hooks_data[1], 
                            isset($hooks_data[2]) ? $hooks_data[2] : 1
                        ];
                    } else {
                        // Treat as a list of registrations (can be strings or [method, p, a] arrays)
                        foreach ($hooks_data as $h) {
                            if (is_string($h)) {
                                $registrations[] = [$h, 10, 1];
                            } elseif (is_array($h) && isset($h[0]) && is_string($h[0])) {
                                $registrations[] = [
                                    $h[0],
                                    isset($h[1]) ? $h[1] : 10,
                                    isset($h[2]) ? $h[2] : 1
                                ];
                            }
                        }
                    }
                }

                foreach ($registrations as $reg) {
                    $this->loader->$loader_method($hook_name, $class, $reg[0], $reg[1], $reg[2]);
                }
            }
        }
    }
  }

	/**
	 * Register all of the hooks related to the public-facing functionality
	 * of the plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function define_public_hooks() {

		$plugin_public = new Xophz_Compass_Xp_Public( $this->get_xophz_compass_xp(), $this->get_version() );

		$this->loader->add_action( 'wp_enqueue_scripts', $plugin_public, 'enqueue_styles' );
		$this->loader->add_action( 'wp_enqueue_scripts', $plugin_public, 'enqueue_scripts' );

	}

	/**
	 * Run the loader to execute all of the hooks with WordPress.
	 *
	 * @since    1.0.0
	 */
	public function run(): void {
		$this->run_hooks();
	}

	/**
	 * The name of the plugin used to uniquely identify it within the context of
	 * WordPress and to define internationalization functionality.
	 *
	 * @since     1.0.0
	 * @return    string    The name of the plugin.
	 */
	public function get_xophz_compass_xp() {
		return $this->plugin_name;
	}

	/**
	 * The reference to the class that orchestrates the hooks with the plugin.
	 *
	 * @since     1.0.0
	 * @return    Xophz_Compass_Xp_Loader    Orchestrates the hooks of the plugin.
	 */
	public function get_loader(): self {
		return $this;
	}

	/**
	 * Retrieve the version number of the plugin.
	 *
	 * @since     1.0.0
	 * @return    string    The version number of the plugin.
	 */
	public function get_version(): string {
		return $this->version;
	}

}
