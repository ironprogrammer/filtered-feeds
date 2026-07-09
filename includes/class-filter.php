<?php
/**
 * Keyword matching and DOM-level item removal.
 *
 * Filtering works on the raw upstream XML so the channel envelope (title, link,
 * image/icon, namespaces) passes through untouched — the feed keeps the origin's
 * identity in the reader. Only <item> (RSS) / <entry> (Atom) nodes are removed.
 */

namespace FilteredFeeds;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Filter {

	/**
	 * Turn a textarea of keyword rules into compiled regex patterns.
	 *
	 * Each non-empty line is one rule. Matching is case-insensitive substring;
	 * `*` is a wildcard (matches any run of characters). Lines beginning with `#`
	 * are treated as comments.
	 *
	 * @param string $keywords Raw textarea contents.
	 * @return string[] Compiled PCRE patterns.
	 */
	public static function compile( $keywords ) {
		$patterns = array();

		$lines = preg_split( '/\r\n|\r|\n/', (string) $keywords );
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}

			// Escape everything, then re-open the wildcard.
			$escaped = preg_quote( $line, '/' );
			$escaped = str_replace( '\*', '.*', $escaped );

			$patterns[] = '/' . $escaped . '/iu';
		}

		return $patterns;
	}

	/**
	 * Filter a feed document, removing items that match any pattern.
	 *
	 * @param string   $xml      Upstream feed body.
	 * @param string[] $patterns Compiled patterns from compile().
	 * @return array { xml:string, kept:int, dropped:int, dropped_titles:string[] } or null on parse failure.
	 */
	public static function apply( $xml, array $patterns ) {
		$doc = new \DOMDocument();

		// Suppress libxml warnings on imperfect real-world feeds; capture failures ourselves.
		// No LIBXML_NOENT: leave entity substitution off, and LIBXML_NONET blocks
		// any network access, so hostile DOCTYPEs can't trigger XXE.
		$prev_errors = libxml_use_internal_errors( true );
		$loaded      = $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev_errors );

		if ( ! $loaded ) {
			return null;
		}

		$items = array();
		foreach ( array( 'item', 'entry' ) as $tag ) {
			$nodes = $doc->getElementsByTagName( $tag );
			foreach ( $nodes as $node ) {
				$items[] = $node;
			}
		}

		$kept           = 0;
		$dropped        = 0;
		$dropped_titles = array();

		// If there are no rules, nothing is dropped — but still count for stats.
		foreach ( $items as $node ) {
			$haystack = self::haystack( $node );

			if ( self::matches( $haystack, $patterns ) ) {
				++$dropped;
				$dropped_titles[] = self::child_text( $node, 'title' );
				$node->parentNode->removeChild( $node );
			} else {
				++$kept;
			}
		}

		return array(
			'xml'            => $doc->saveXML(),
			'kept'           => $kept,
			'dropped'        => $dropped,
			'dropped_titles' => array_values( array_filter( $dropped_titles, 'strlen' ) ),
		);
	}

	/**
	 * Quick check: does this body parse as an RSS/Atom/RDF feed?
	 *
	 * Used by feed discovery to tell a real feed from an HTML landing page.
	 *
	 * @param string $xml Candidate body.
	 * @return bool
	 */
	public static function is_feed( $xml ) {
		if ( '' === trim( (string) $xml ) ) {
			return false;
		}

		$doc  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$ok   = $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		if ( ! $ok || ! $doc->documentElement ) {
			return false;
		}

		// RSS 2.0 => <rss>, Atom => <feed>, RSS 1.0 => <RDF>.
		return in_array( $doc->documentElement->localName, array( 'rss', 'feed', 'RDF' ), true );
	}

	/**
	 * Extract the feed's channel/feed title (used to prefill a feed name).
	 *
	 * @param string $xml Upstream feed body.
	 * @return string Empty string if it can't be parsed.
	 */
	public static function channel_title( $xml ) {
		$doc = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$ok   = $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		if ( ! $ok ) {
			return '';
		}

		// RSS: channel > title. Atom: feed > title. Grab the first title that is a
		// direct child of channel/feed, not an item title.
		foreach ( array( 'channel', 'feed' ) as $container_tag ) {
			$containers = $doc->getElementsByTagName( $container_tag );
			if ( $containers->length > 0 ) {
				$container = $containers->item( 0 );
				foreach ( $container->childNodes as $child ) {
					if ( $child instanceof \DOMElement && 'title' === $child->localName ) {
						return trim( $child->textContent );
					}
				}
			}
		}

		return '';
	}

	/**
	 * Does the haystack match any pattern?
	 *
	 * @param string   $haystack Concatenated searchable text.
	 * @param string[] $patterns Compiled patterns.
	 * @return bool
	 */
	public static function matches( $haystack, array $patterns ) {
		if ( '' === $haystack ) {
			return false;
		}
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $haystack ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build the searchable text for an item: title, categories, and description/excerpt.
	 *
	 * @param \DOMElement $node item/entry element.
	 * @return string
	 */
	private static function haystack( \DOMElement $node ) {
		$parts = array();

		// Titles (RSS <title>, Atom <title>).
		$parts[] = self::child_text( $node, 'title' );

		// Categories: RSS <category> text, Atom <category term="">, plus common
		// taxonomy-ish fields publishers use (media:keywords, dc:subject).
		foreach ( $node->childNodes as $child ) {
			if ( ! ( $child instanceof \DOMElement ) ) {
				continue;
			}
			$local = $child->localName;
			if ( 'category' === $local ) {
				$parts[] = $child->textContent;
				if ( $child->hasAttribute( 'term' ) ) {
					$parts[] = $child->getAttribute( 'term' );
				}
				if ( $child->hasAttribute( 'label' ) ) {
					$parts[] = $child->getAttribute( 'label' );
				}
			} elseif ( in_array( $local, array( 'keywords', 'subject' ), true ) ) {
				$parts[] = $child->textContent;
			}
		}

		// Description / summary (the RSS excerpt), which the user opted to include.
		$parts[] = self::child_text( $node, 'description' );
		$parts[] = self::child_text( $node, 'summary' );

		$text = implode( "\n", array_filter( $parts, 'strlen' ) );
		return trim( $text );
	}

	/**
	 * First direct child element text by local name (namespace-agnostic).
	 *
	 * @param \DOMElement $node  Parent element.
	 * @param string      $local Local tag name.
	 * @return string
	 */
	private static function child_text( \DOMElement $node, $local ) {
		foreach ( $node->childNodes as $child ) {
			if ( $child instanceof \DOMElement && $child->localName === $local ) {
				return trim( $child->textContent );
			}
		}
		return '';
	}
}
