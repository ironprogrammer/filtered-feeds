<?php
/**
 * REST endpoints under filtered-feeds/v1.
 *
 * - GET  /stats            Diagnostic counts per feed (read-only).
 * - POST /preview          Dry-run a URL + keywords: which items are kept vs dropped.
 *
 * Feed CRUD itself goes through the core /wp/v2/settings endpoint (see Store).
 */

namespace FilteredFeeds;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rest_Controller {

	const NAMESPACE = 'filtered-feeds/v1';

	/**
	 * Register routes.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Define the routes.
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/stats',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_stats' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/preview',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'url'      => array(
						'type'              => 'string',
						'required'          => true,
						'format'            => 'uri',
						'sanitize_callback' => 'esc_url_raw',
					),
					'keywords' => array(
						'type'              => 'string',
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);
	}

	/**
	 * Only administrators (users who can manage options) may read stats or preview.
	 *
	 * @return bool
	 */
	public function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Return per-feed stats keyed by slug.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_stats() {
		return rest_ensure_response( Store::get_stats() );
	}

	/**
	 * Dry-run filtering against a live upstream fetch.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview( \WP_REST_Request $request ) {
		$url      = $request->get_param( 'url' );
		$keywords = $request->get_param( 'keywords' );

		$resolved = $this->resolve_feed( $url );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$body     = $resolved['body'];
		$patterns = Filter::compile( $keywords );

		$kept    = Filter::apply( $body, array() );        // no rules => everything kept, gives total & titles
		$applied = Filter::apply( $body, $patterns );

		if ( null === $kept || null === $applied ) {
			return new \WP_Error(
				'ff_parse_failed',
				__( 'Could not find an RSS or Atom feed at that URL.', 'filtered-feeds' ),
				array( 'status' => 422 )
			);
		}

		return rest_ensure_response(
			array(
				'title'          => Filter::channel_title( $body ),
				'resolved_url'   => $resolved['url'],
				'total'          => $kept['kept'],
				'kept'           => $applied['kept'],
				'dropped'        => $applied['dropped'],
				'dropped_titles' => $applied['dropped_titles'],
			)
		);
	}

	/**
	 * Resolve a URL to an actual feed body.
	 *
	 * If the URL already returns a feed, use it as-is. Otherwise treat the
	 * response as an HTML page and look for a feed: first any `<link
	 * rel="alternate">` feed the page advertises, then the conventional
	 * `/feed/` path. Returns the URL that actually yielded the feed so the
	 * caller can store the resolved address rather than the landing page.
	 *
	 * @param string $url User-supplied URL.
	 * @return array|\WP_Error { url:string, body:string } or a fetch error.
	 */
	private function resolve_feed( $url ) {
		$response = $this->http_get( $url );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'ff_fetch_failed', $response->get_error_message(), array( 'status' => 502 ) );
		}

		$body = wp_remote_retrieve_body( $response );

		if ( Filter::is_feed( $body ) ) {
			return array(
				'url'  => $url,
				'body' => $body,
			);
		}

		// Not a feed — try the candidates advertised by (or conventional for) the page.
		foreach ( $this->discover_candidates( $body, $url ) as $candidate ) {
			$try = $this->http_get( $candidate );
			if ( is_wp_error( $try ) || 200 !== wp_remote_retrieve_response_code( $try ) ) {
				continue;
			}
			$try_body = wp_remote_retrieve_body( $try );
			if ( Filter::is_feed( $try_body ) ) {
				return array(
					'url'  => $candidate,
					'body' => $try_body,
				);
			}
		}

		// Hand back the original body; the caller reports the parse failure.
		return array(
			'url'  => $url,
			'body' => $body,
		);
	}

	/**
	 * Feed URLs to try for an HTML page, best guess first.
	 *
	 * @param string $html HTML body of the landing page.
	 * @param string $base URL the HTML was fetched from (for resolving relatives).
	 * @return string[] De-duplicated absolute candidate URLs.
	 */
	private function discover_candidates( $html, $base ) {
		$candidates = array();

		if ( '' !== trim( (string) $html ) ) {
			$doc  = new \DOMDocument();
			$prev = libxml_use_internal_errors( true );
			$doc->loadHTML( $html, LIBXML_NONET );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );

			foreach ( $doc->getElementsByTagName( 'link' ) as $link ) {
				$rel  = strtolower( $link->getAttribute( 'rel' ) );
				$type = strtolower( $link->getAttribute( 'type' ) );
				$href = trim( $link->getAttribute( 'href' ) );
				if ( '' === $href || false === strpos( $rel, 'alternate' ) ) {
					continue;
				}
				if ( 'application/rss+xml' === $type || 'application/atom+xml' === $type || 'application/feed+json' === $type ) {
					$candidates[] = \WP_Http::make_absolute_url( $href, $base );
				}
			}
		}

		// Conventional fallback: WordPress and many CMSes expose /feed/.
		$candidates[] = \WP_Http::make_absolute_url( 'feed/', trailingslashit( $base ) );

		return array_values( array_unique( array_filter( $candidates ) ) );
	}

	/**
	 * Shared HTTP GET with the plugin's timeout and user agent.
	 *
	 * @param string $url URL to fetch.
	 * @return array|\WP_Error
	 */
	private function http_get( $url ) {
		return wp_remote_get(
			$url,
			array(
				'timeout'    => 15,
				'user-agent' => 'FilteredFeeds/' . FILTERED_FEEDS_VERSION . '; ' . home_url( '/' ),
			)
		);
	}
}
