<?php
/**
 * REST API for Canonical i18n Skills Search & Resolution
 *
 * - GET  /xp/v1/skills/search  : fast prefix/alias autocomplete ranked by prefix + usage_count
 * - POST /xp/v1/skills/resolve : normalizes labels to canonical slugs, registers new community tags
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/skills
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Xophz_Compass_Xp_Skills_Rest {

	private $plugin_name;
	private $version;

	public $action_hooks = array(
		'rest_api_init' => array( 'register_routes', 10 ),
	);

	public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
		$this->plugin_name = $plugin_name;
		$this->version     = $version;
	}

	public function register_routes(): void {
		register_rest_route(
			'xp/v1',
			'/skills/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_search_skills' ),
				'permission_callback' => 'is_user_logged_in',
				'args'                => array(
					'q'        => array( 'type' => 'string', 'default' => '' ),
					'locale'   => array( 'type' => 'string', 'default' => 'en' ),
					'category' => array( 'type' => 'string', 'default' => '' ),
					'limit'    => array( 'type' => 'integer', 'default' => 12 ),
				),
			)
		);

		register_rest_route(
			'xp/v1',
			'/skills/resolve',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_resolve_skills' ),
				'permission_callback' => 'is_user_logged_in',
			)
		);
	}

	/**
	 * Search skills by localized label, alias, or canonical slug with automatic 'en' fallback.
	 */
	public function rest_search_skills( WP_REST_Request $request ) {
		global $wpdb;
		$t        = Xophz_Compass_Xp_Skills_Schema::table_names();
		$q        = trim( sanitize_text_field( (string) $request->get_param( 'q' ) ) );
		$locale   = self::sanitize_locale( (string) $request->get_param( 'locale' ) );
		$category = sanitize_key( (string) $request->get_param( 'category' ) );
		$limit    = max( 1, min( 25, (int) $request->get_param( 'limit' ) ) );

		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $category ) {
			$where[]  = 's.category = %s';
			$params[] = $category;
		}

		$order_sql = 's.usage_count DESC, COALESCE(loc.label, en.label, s.slug) ASC';

		if ( '' !== $q ) {
			$like_any    = '%' . $wpdb->esc_like( $q ) . '%';
			$like_prefix = $wpdb->esc_like( $q ) . '%';
			$where[]     = '(COALESCE(loc.label, en.label, s.slug) LIKE %s OR COALESCE(loc.aliases, en.aliases, \'\') LIKE %s OR s.slug LIKE %s)';
			$params[]    = $like_any;
			$params[]    = $like_any;
			$params[]    = $like_any;
			$order_sql   = $wpdb->prepare(
				'CASE WHEN COALESCE(loc.label, en.label, s.slug) LIKE %s THEN 0 ELSE 1 END ASC, s.usage_count DESC, COALESCE(loc.label, en.label, s.slug) ASC',
				$like_prefix
			);
		}

		$sql = "SELECT s.slug, s.category, s.usage_count, s.status,
		               COALESCE(loc.label, en.label, s.slug) AS label,
		               COALESCE(loc.aliases, en.aliases, '') AS aliases
		        FROM {$t['skills']} s
		        LEFT JOIN {$t['labels']} loc ON loc.skill_id = s.id AND loc.locale = %s
		        LEFT JOIN {$t['labels']} en  ON en.skill_id  = s.id AND en.locale  = 'en'
		        WHERE " . implode( ' AND ', $where ) . "
		        ORDER BY {$order_sql}
		        LIMIT %d";

		$query_params = array_merge( array( $locale ), $params, array( $limit ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $query_params ), ARRAY_A );

		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = array(
				'slug'       => (string) $row['slug'],
				'label'      => (string) $row['label'],
				'category'   => (string) $row['category'],
				'usageCount' => (int) $row['usage_count'],
				'status'     => (string) $row['status'],
			);
		}

		return rest_ensure_response(
			array(
				'locale' => $locale,
				'query'  => $q,
				'skills' => $items,
			)
		);
	}

	/**
	 * Normalize a list of user-supplied skill strings into canonical slugs (creating community skills if new).
	 */
	public function rest_resolve_skills( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		$raw    = is_array( $params['skills'] ?? null ) ? $params['skills'] : array();
		$locale = self::sanitize_locale( (string) ( $params['locale'] ?? 'en' ) );

		$resolved = self::record_user_skills( $raw, $locale );
		return rest_ensure_response( array( 'skills' => $resolved ) );
	}

	/**
	 * Upsert any new community skills and increment usage_count for each equipped skill.
	 *
	 * @param array<int, mixed> $raw_skills
	 * @return array<int, array<string, mixed>>
	 */
	public static function record_user_skills( array $raw_skills, string $locale = 'en' ): array {
		global $wpdb;
		$t      = Xophz_Compass_Xp_Skills_Schema::table_names();
		$locale = self::sanitize_locale( $locale );
		$seen   = array();
		$out    = array();

		foreach ( $raw_skills as $item ) {
			$label = sanitize_text_field( (string) $item );
			if ( '' === $label ) {
				continue;
			}
			$slug = Xophz_Compass_Xp_Skills_Schema::slugify( $label );
			if ( '' === $slug || isset( $seen[ $slug ] ) ) {
				continue;
			}
			$seen[ $slug ] = true;

			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$t['skills']} (slug, category, usage_count, status)
					 VALUES (%s, 'community', 1, 'community')
					 ON DUPLICATE KEY UPDATE usage_count = usage_count + 1",
					$slug
				)
			);

			$skill_id = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT id FROM {$t['skills']} WHERE slug = %s LIMIT 1", $slug )
			);
			if ( $skill_id > 0 ) {
				$wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO {$t['labels']} (skill_id, locale, label, aliases)
						 VALUES (%d, %s, %s, '')",
						$skill_id,
						$locale,
						$label
					)
				);
			}

			$out[] = array(
				'slug'  => $slug,
				'label' => $label,
			);
		}

		return $out;
	}

	private static function sanitize_locale( string $raw ): string {
		$clean = strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', trim( $raw ) ) );
		if ( '' === $clean ) {
			return 'en';
		}
		return substr( explode( '_', str_replace( '-', '_', $clean ) )[0], 0, 16 );
	}
}
