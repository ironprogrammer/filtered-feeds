<?php
/**
 * Persistence for feed configurations and diagnostic stats.
 *
 * Feed configs live in a single option exposed through the core /wp/v2/settings
 * REST endpoint (the standard WordPress way), so the admin app reads and writes
 * them with @wordpress/core-data. Stats are a separate, server-managed option.
 */

namespace FilteredFeeds;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Store {

	const OPTION_FEEDS = 'filtered_feeds_configs';
	const OPTION_STATS = 'filtered_feeds_stats';
	const OPTION_BASE  = 'filtered_feeds_base';
	const OPTION_FLUSH = 'filtered_feeds_flush_needed';
	const DEFAULT_BASE = 'filtered-feeds';

	/**
	 * Register options with the REST-enabled settings API.
	 */
	public static function register() {
		register_setting(
			'filtered_feeds',
			self::OPTION_BASE,
			array(
				'type'              => 'string',
				'description'       => __( 'URL path segment that filtered feeds live under.', 'filtered-feeds' ),
				'default'           => self::DEFAULT_BASE,
				'sanitize_callback' => array( __CLASS__, 'sanitize_base' ),
				'show_in_rest'      => true,
			)
		);

		// When the path segment changes, defer a rewrite flush to the next init,
		// once the rule has been re-registered with the new value.
		add_action(
			'update_option_' . self::OPTION_BASE,
			static function () {
				update_option( self::OPTION_FLUSH, 1, false );
			}
		);

		register_setting(
			'filtered_feeds',
			self::OPTION_FEEDS,
			array(
				'type'              => 'array',
				'description'       => __( 'Configured filtered feeds.', 'filtered-feeds' ),
				'default'           => array(),
				'sanitize_callback' => array( __CLASS__, 'sanitize_feeds' ),
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array(
							'type'                 => 'object',
							'properties'           => array(
								'id'       => array( 'type' => 'string' ),
								'name'     => array( 'type' => 'string' ),
								'url'      => array(
									'type'   => 'string',
									'format' => 'uri',
								),
								'keywords' => array( 'type' => 'string' ),
							),
							'additionalProperties' => false,
						),
					),
				),
			)
		);
	}

	/**
	 * Normalize the feeds array on save: assign slugs, trim, dedupe ids.
	 *
	 * @param mixed $feeds Raw value from the REST/settings save.
	 * @return array
	 */
	public static function sanitize_feeds( $feeds ) {
		if ( ! is_array( $feeds ) ) {
			return array();
		}

		$clean = array();
		$seen  = array();

		foreach ( $feeds as $feed ) {
			if ( ! is_array( $feed ) ) {
				continue;
			}

			$name = isset( $feed['name'] ) ? sanitize_text_field( $feed['name'] ) : '';
			$url  = isset( $feed['url'] ) ? esc_url_raw( trim( (string) $feed['url'] ) ) : '';

			// A feed needs at least a source URL to be useful.
			if ( '' === $url ) {
				continue;
			}

			if ( '' === $name ) {
				$host = wp_parse_url( $url, PHP_URL_HOST );
				$name = $host ? $host : __( 'Untitled feed', 'filtered-feeds' );
			}

			// Derive a stable slug from the id (if editing) or the name.
			$base = isset( $feed['id'] ) && '' !== $feed['id'] ? $feed['id'] : $name;
			$slug = sanitize_title( $base );
			if ( '' === $slug ) {
				$slug = 'feed';
			}

			// Guarantee uniqueness.
			$candidate = $slug;
			$suffix    = 2;
			while ( isset( $seen[ $candidate ] ) ) {
				$candidate = $slug . '-' . $suffix;
				++$suffix;
			}
			$seen[ $candidate ] = true;

			$keywords = isset( $feed['keywords'] ) ? (string) $feed['keywords'] : '';
			// Keep newlines; strip tags and control junk without collapsing lines.
			$keywords = sanitize_textarea_field( $keywords );

			$clean[] = array(
				'id'       => $candidate,
				'name'     => $name,
				'url'      => $url,
				'keywords' => $keywords,
			);
		}

		return $clean;
	}

	/**
	 * Normalize the URL path segment, falling back to the default when empty.
	 *
	 * @param mixed $base Raw value.
	 * @return string
	 */
	public static function sanitize_base( $base ) {
		$slug = sanitize_title( (string) $base );
		return '' !== $slug ? $slug : self::DEFAULT_BASE;
	}

	/**
	 * The current URL path segment (e.g. "filtered-feed").
	 *
	 * @return string
	 */
	public static function get_base() {
		$base = get_option( self::OPTION_BASE, self::DEFAULT_BASE );
		$base = sanitize_title( (string) $base );
		return '' !== $base ? $base : self::DEFAULT_BASE;
	}

	/**
	 * All configured feeds.
	 *
	 * @return array
	 */
	public static function get_feeds() {
		$feeds = get_option( self::OPTION_FEEDS, array() );
		return is_array( $feeds ) ? $feeds : array();
	}

	/**
	 * Look up one feed by slug.
	 *
	 * @param string $slug Feed slug.
	 * @return array|null
	 */
	public static function get_feed( $slug ) {
		foreach ( self::get_feeds() as $feed ) {
			if ( isset( $feed['id'] ) && $feed['id'] === $slug ) {
				return $feed;
			}
		}
		return null;
	}

	/**
	 * Read all stats.
	 *
	 * @return array
	 */
	public static function get_stats() {
		$stats = get_option( self::OPTION_STATS, array() );
		return is_array( $stats ) ? $stats : array();
	}

	/**
	 * Record the outcome of a fetch/filter pass for a feed.
	 *
	 * @param string $slug     Feed slug.
	 * @param array  $outcome  { kept:int, dropped:int, dropped_titles:string[], status:string }
	 */
	public static function record_stats( $slug, array $outcome ) {
		$all = self::get_stats();

		$prev  = isset( $all[ $slug ] ) ? $all[ $slug ] : array();
		$total = isset( $prev['total_dropped'] ) ? (int) $prev['total_dropped'] : 0;

		$dropped_titles = isset( $outcome['dropped_titles'] ) ? array_values( $outcome['dropped_titles'] ) : array();

		$all[ $slug ] = array(
			'last_fetch'     => time(),
			'last_kept'      => isset( $outcome['kept'] ) ? (int) $outcome['kept'] : 0,
			'last_dropped'   => isset( $outcome['dropped'] ) ? (int) $outcome['dropped'] : 0,
			'total_dropped'  => $total + ( isset( $outcome['dropped'] ) ? (int) $outcome['dropped'] : 0 ),
			'recent_dropped' => array_slice( $dropped_titles, 0, 10 ),
			'status'         => isset( $outcome['status'] ) ? $outcome['status'] : 'ok',
		);

		update_option( self::OPTION_STATS, $all, false );
	}
}
