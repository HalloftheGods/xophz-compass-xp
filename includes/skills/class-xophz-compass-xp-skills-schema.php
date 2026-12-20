<?php
/**
 * Canonical i18n Skills Catalog Schema & Seeder
 *
 * Shared multisite tables:
 * - {base_prefix}hog_skills       : language-neutral canonical slugs, category, usage_count, status
 * - {base_prefix}hog_skill_labels : per-locale display labels + searchable aliases (en, es, ja, ...)
 *
 * Designed to scale cleanly to 1,000-5,000+ skills (e.g. ESCO / O*NET imports) without
 * bloating wp_terms or breaking cross-language matching.
 *
 * @package    Xophz_Compass_Xp
 * @subpackage Xophz_Compass_Xp/includes/skills
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Xophz_Compass_Xp_Skills_Schema {

	const VERSION = '1';
	const OPTION  = 'hog_skills_db_version';

	private $plugin_name;
	private $version;

	public $action_hooks = array(
		'init' => array( 'maybe_install', 6 ),
	);

	public function __construct( $plugin_name = 'xophz-compass-xp', $version = '1.0.0' ) {
		$this->plugin_name = $plugin_name;
		$this->version     = $version;
	}

	/**
	 * Shared network table names (uses base_prefix so all multisite blogs share one canonical catalog).
	 */
	public static function table_names( ?string $prefix = null ): array {
		global $wpdb;
		$p = $prefix ?? $wpdb->base_prefix;

		return array(
			'skills' => "{$p}hog_skills",
			'labels' => "{$p}hog_skill_labels",
		);
	}

	/**
	 * Normalize a display label into a canonical language-neutral slug.
	 */
	public static function slugify( string $raw ): string {
		$clean = strtolower( trim( $raw ) );
		$clean = str_replace( array( 'c++', 'c#', '.net', 'node.js', 'vue.js', 'next.js', 'nuxt.js' ), array( 'cpp', 'csharp', 'dotnet', 'nodejs', 'vue-js', 'nextjs', 'nuxtjs' ), $clean );
		$slug  = preg_replace( '/[^a-z0-9]+/', '-', $clean );
		$slug  = trim( (string) $slug, '-' );
		return substr( $slug, 0, 80 );
	}

	/**
	 * Ensure tables exist and starter canonical skills are seeded once per schema version.
	 */
	public function maybe_install(): void {
		$installed = (string) get_site_option( self::OPTION, '' );
		if ( self::VERSION === $installed ) {
			return;
		}
		self::install();
	}

	/**
	 * Create tables via dbDelta and seed starter canonical skills.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$t       = self::table_names();
		$charset = $wpdb->get_charset_collate();

		$sql_skills = "CREATE TABLE {$t['skills']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  slug varchar(80) NOT NULL,
  category varchar(40) NOT NULL DEFAULT 'general',
  usage_count int(11) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'canonical',
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY category_usage (category, usage_count),
  KEY status_usage (status, usage_count)
) {$charset};";

		$sql_labels = "CREATE TABLE {$t['labels']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  skill_id bigint(20) unsigned NOT NULL,
  locale varchar(16) NOT NULL DEFAULT 'en',
  label varchar(120) NOT NULL,
  aliases varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY skill_locale (skill_id, locale),
  KEY locale_label (locale, label(60))
) {$charset};";

		dbDelta( $sql_skills );
		dbDelta( $sql_labels );

		self::seed_batch( self::starter_skills(), 'en', 'canonical' );
		update_site_option( self::OPTION, self::VERSION );
	}

	/**
	 * Idempotently insert or update a batch of skills and their localized labels.
	 * Accepts rows of [ 'slug'?, 'label', 'category'?, 'aliases'? ] for bulk ESCO/O*NET imports.
	 *
	 * @param array<int, array<string, string>> $items
	 */
	public static function seed_batch( array $items, string $locale = 'en', string $status = 'canonical' ): int {
		global $wpdb;
		$t      = self::table_names();
		$locale = substr( preg_replace( '/[^a-zA-Z0-9_-]/', '', strtolower( $locale ) ), 0, 16 ) ?: 'en';
		$status = in_array( $status, array( 'canonical', 'community' ), true ) ? $status : 'canonical';
		$count  = 0;

		foreach ( $items as $item ) {
			$label = sanitize_text_field( (string) ( $item['label'] ?? '' ) );
			if ( '' === $label ) {
				continue;
			}
			$slug     = ! empty( $item['slug'] ) ? self::slugify( (string) $item['slug'] ) : self::slugify( $label );
			$category = sanitize_key( (string) ( $item['category'] ?? 'general' ) ) ?: 'general';
			$aliases  = substr( sanitize_text_field( (string) ( $item['aliases'] ?? '' ) ), 0, 255 );
			if ( '' === $slug ) {
				continue;
			}

			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$t['skills']} (slug, category, status) VALUES (%s, %s, %s)",
					$slug,
					$category,
					$status
				)
			);

			$skill_id = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT id FROM {$t['skills']} WHERE slug = %s LIMIT 1", $slug )
			);
			if ( $skill_id <= 0 ) {
				continue;
			}

			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$t['labels']} (skill_id, locale, label, aliases)
					 VALUES (%d, %s, %s, %s)
					 ON DUPLICATE KEY UPDATE label = VALUES(label), aliases = VALUES(aliases)",
					$skill_id,
					$locale,
					$label,
					$aliases
				)
			);
			$count++;
		}

		return $count;
	}

	/**
	 * Curated starter catalog spanning engineering, design, creative, audio, gaming, AI, growth, and ops.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function starter_skills(): array {
		return array(
			// Engineering & Systems
			array( 'slug' => 'typescript', 'label' => 'TypeScript', 'category' => 'engineering', 'aliases' => 'ts, javascript, js' ),
			array( 'slug' => 'javascript', 'label' => 'JavaScript', 'category' => 'engineering', 'aliases' => 'js, es6, ecmascript' ),
			array( 'slug' => 'vue-js', 'label' => 'Vue.js', 'category' => 'engineering', 'aliases' => 'vue, vue3, nuxt' ),
			array( 'slug' => 'react', 'label' => 'React', 'category' => 'engineering', 'aliases' => 'reactjs, jsx, nextjs' ),
			array( 'slug' => 'svelte', 'label' => 'Svelte', 'category' => 'engineering', 'aliases' => 'sveltekit' ),
			array( 'slug' => 'php', 'label' => 'PHP', 'category' => 'engineering', 'aliases' => 'laravel, wordpress' ),
			array( 'slug' => 'wordpress', 'label' => 'WordPress', 'category' => 'engineering', 'aliases' => 'wp, gutenberg, woocommerce' ),
			array( 'slug' => 'python', 'label' => 'Python', 'category' => 'engineering', 'aliases' => 'py, django, fastapi' ),
			array( 'slug' => 'rust', 'label' => 'Rust', 'category' => 'engineering', 'aliases' => 'cargo, wasm' ),
			array( 'slug' => 'go', 'label' => 'Go', 'category' => 'engineering', 'aliases' => 'golang' ),
			array( 'slug' => 'nodejs', 'label' => 'Node.js', 'category' => 'engineering', 'aliases' => 'node, express, pnpm' ),
			array( 'slug' => 'sql', 'label' => 'SQL', 'category' => 'engineering', 'aliases' => 'mysql, postgres, sqlite' ),
			array( 'slug' => 'graphql', 'label' => 'GraphQL', 'category' => 'engineering', 'aliases' => 'api, apollo' ),
			array( 'slug' => 'rest-api', 'label' => 'REST APIs', 'category' => 'engineering', 'aliases' => 'http, backend, webhooks' ),
			array( 'slug' => 'docker', 'label' => 'Docker', 'category' => 'ops', 'aliases' => 'containers, compose' ),
			array( 'slug' => 'linux', 'label' => 'Linux', 'category' => 'ops', 'aliases' => 'bash, sysadmin, server' ),
			array( 'slug' => 'cloudflare', 'label' => 'Cloudflare', 'category' => 'ops', 'aliases' => 'workers, edge, cdn, dns' ),
			array( 'slug' => 'devops', 'label' => 'DevOps', 'category' => 'ops', 'aliases' => 'ci-cd, deploy, infra' ),
			array( 'slug' => 'security', 'label' => 'Cybersecurity', 'category' => 'ops', 'aliases' => 'infosec, appsec, pentesting' ),
			array( 'slug' => 'webassembly', 'label' => 'WebAssembly', 'category' => 'engineering', 'aliases' => 'wasm' ),
			array( 'slug' => 'webgl', 'label' => 'WebGL & Shaders', 'category' => 'engineering', 'aliases' => 'glsl, threejs, canvas, 3d' ),
			array( 'slug' => 'css-architecture', 'label' => 'CSS & Design Systems', 'category' => 'design', 'aliases' => 'scss, tailwind, styling' ),
			array( 'slug' => 'mobile-dev', 'label' => 'Mobile Development', 'category' => 'engineering', 'aliases' => 'ios, android, capacitor, swift, kotlin' ),
			// AI & Data
			array( 'slug' => 'ai-agents', 'label' => 'AI Agents', 'category' => 'ai', 'aliases' => 'llm, mcp, automation' ),
			array( 'slug' => 'prompt-engineering', 'label' => 'Prompt Engineering', 'category' => 'ai', 'aliases' => 'llm, evals, ai' ),
			array( 'slug' => 'machine-learning', 'label' => 'Machine Learning', 'category' => 'ai', 'aliases' => 'ml, pytorch, data science' ),
			array( 'slug' => 'data-analytics', 'label' => 'Data Analytics', 'category' => 'ai', 'aliases' => 'ga4, bi, metrics, dashboards' ),
			// Design & Craft
			array( 'slug' => 'ui-ux-design', 'label' => 'UI/UX Design', 'category' => 'design', 'aliases' => 'figma, product design, wireframing' ),
			array( 'slug' => 'pixel-art', 'label' => 'Pixel Art', 'category' => 'creative', 'aliases' => 'sprites, aseprite, retro' ),
			array( 'slug' => 'graphic-design', 'label' => 'Graphic Design', 'category' => 'design', 'aliases' => 'branding, photoshop, illustrator' ),
			array( 'slug' => 'brand-identity', 'label' => 'Brand Identity', 'category' => 'design', 'aliases' => 'logos, typography, visual identity' ),
			array( 'slug' => '3d-modeling', 'label' => '3D Modeling', 'category' => 'creative', 'aliases' => 'blender, cad, sculpting' ),
			array( 'slug' => 'motion-design', 'label' => 'Motion Design', 'category' => 'creative', 'aliases' => 'animation, after effects, lottie' ),
			array( 'slug' => 'illustration', 'label' => 'Illustration', 'category' => 'creative', 'aliases' => 'drawing, concept art, procreate' ),
			// Audio, Video & Gaming
			array( 'slug' => 'sound-design', 'label' => 'Sound Design', 'category' => 'audio', 'aliases' => 'sfx, foley, synth, audio' ),
			array( 'slug' => 'music-production', 'label' => 'Music Production', 'category' => 'audio', 'aliases' => 'ableton, fl studio, mixing, mastering' ),
			array( 'slug' => 'chiptune', 'label' => 'Chiptune', 'category' => 'audio', 'aliases' => '8-bit, retro music, tracker' ),
			array( 'slug' => 'video-editing', 'label' => 'Video Editing', 'category' => 'creative', 'aliases' => 'premiere, davinci, youtube' ),
			array( 'slug' => 'game-design', 'label' => 'Game Design', 'category' => 'gaming', 'aliases' => 'mechanics, level design, rpg' ),
			array( 'slug' => 'godot', 'label' => 'Godot Engine', 'category' => 'gaming', 'aliases' => 'gdscript, indie games' ),
			array( 'slug' => 'unity', 'label' => 'Unity', 'category' => 'gaming', 'aliases' => 'csharp, game dev' ),
			array( 'slug' => 'unreal-engine', 'label' => 'Unreal Engine', 'category' => 'gaming', 'aliases' => 'ue5, blueprints, cpp' ),
			array( 'slug' => 'worldbuilding', 'label' => 'Worldbuilding & Lore', 'category' => 'creative', 'aliases' => 'storytelling, narrative, writing' ),
			// Growth, Strategy & Community
			array( 'slug' => 'marketing', 'label' => 'Marketing', 'category' => 'growth', 'aliases' => 'growth, campaigns, acquisition' ),
			array( 'slug' => 'seo', 'label' => 'SEO', 'category' => 'growth', 'aliases' => 'search, organic traffic, content' ),
			array( 'slug' => 'copywriting', 'label' => 'Copywriting', 'category' => 'growth', 'aliases' => 'writing, messaging, landing pages' ),
			array( 'slug' => 'community-building', 'label' => 'Community Building', 'category' => 'community', 'aliases' => 'discord, moderation, events' ),
			array( 'slug' => 'product-strategy', 'label' => 'Product Strategy', 'category' => 'business', 'aliases' => 'roadmap, pm, discovery' ),
			array( 'slug' => 'project-management', 'label' => 'Project Management', 'category' => 'business', 'aliases' => 'agile, sprints, scrum' ),
			array( 'slug' => 'sales', 'label' => 'Sales & Partnerships', 'category' => 'business', 'aliases' => 'bizdev, outreach, closing' ),
			array( 'slug' => 'ecommerce', 'label' => 'E-Commerce', 'category' => 'business', 'aliases' => 'woocommerce, shopify, stripe, pos' ),
			array( 'slug' => 'streaming', 'label' => 'Livestreaming', 'category' => 'community', 'aliases' => 'twitch, obs, broadcasting' ),
			array( 'slug' => 'podcasting', 'label' => 'Podcasting', 'category' => 'audio', 'aliases' => 'hosting, interviews, audio' ),
			array( 'slug' => 'photography', 'label' => 'Photography', 'category' => 'creative', 'aliases' => 'camera, portraits, lightroom' ),
			array( 'slug' => 'hardware-iot', 'label' => 'Hardware & IoT', 'category' => 'engineering', 'aliases' => 'arduino, raspberry pi, electronics, robotics' ),
		);
	}
}
