<?php
/**
 * Per-field sanitization for the settings form.
 *
 * @package SmartImageMatcher\Settings
 * @since   3.0.0
 */

declare( strict_types=1 );

namespace SmartImageMatcher\Settings;

use SmartImageMatcher\Domain\PostStatuses;
use SmartImageMatcher\Premium\FiaaCron;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Sanitizer
 *
 * @since 3.0.0
 */
class Sanitizer {

	/**
	 * Sanitize the full settings array from $_POST.
	 *
	 * Called by register_setting() sanitize_callback.
	 *
	 * @since 3.0.0
	 * @param mixed $raw Raw input (must be array).
	 * @return array<string, mixed>
	 */
	public function sanitize( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return Settings::all();
		}

		$current = Settings::all();

		return array(
			// Matching.
			'match_mode' => in_array( $raw['match_mode'] ?? '', array( 'keyword', 'ai' ), true )
				? $raw['match_mode']
				: $current['match_mode'],

			'confidence_threshold' => max( 0, min( 100, (int) ( $raw['confidence_threshold'] ?? 70 ) ) ),

			'auto_insert_threshold' => ( static function () use ( $raw ) {
				$review = max( 0, min( 100, (int) ( $raw['confidence_threshold'] ?? 70 ) ) );
				$auto   = max( 0, min( 100, (int) ( $raw['auto_insert_threshold'] ?? 90 ) ) );
				return $auto < $review ? $review : $auto;
			} )(),

			'hierarchy_mode' => in_array( $raw['hierarchy_mode'] ?? '', array( 'all', 'primary', 'smart' ), true )
				? $raw['hierarchy_mode']
				: $current['hierarchy_mode'],

			'heading_overlap_threshold' => max( 0, min( 100, (int) ( $raw['heading_overlap_threshold'] ?? 70 ) ) ),

			'max_matches_per_heading' => max( 1, min( 10, (int) ( $raw['max_matches_per_heading'] ?? 3 ) ) ),

			'minimum_image_spacing' => max( 0, min( 5000, (int) ( $raw['minimum_image_spacing'] ?? 300 ) ) ),
			'cache_match_results_duration' => max( 0, min( 86400, (int) ( $raw['cache_match_results_duration'] ?? 3600 ) ) ),

			// Linguistics.
			'enable_stemming'          => ! empty( $raw['enable_stemming'] ),
			'enable_spelling_variants' => ! empty( $raw['enable_spelling_variants'] ),
			'whitelisted_short_words'  => sanitize_text_field( wp_unslash( $raw['whitelisted_short_words'] ?? 'io' ) ),

			// Featured Images.
			'fiaa_auto_assign_on_upload'  => ! empty( $raw['fiaa_auto_assign_on_upload'] ),
			'fiaa_upload_post_types'      => $this->postTypeList( $raw['fiaa_upload_post_types'] ?? 'post,page' ),
			'fiaa_excluded_image_slugs'   => $this->excludedImageSlugs( $raw['fiaa_excluded_image_slugs'] ?? '' ),
			'fiaa_cron_enabled'           => ! empty( $raw['fiaa_cron_enabled'] ),
			'fiaa_cron_interval' => in_array( $raw['fiaa_cron_interval'] ?? 'daily', FiaaCron::ALLOWED_INTERVALS, true )
				? $raw['fiaa_cron_interval']
				: 'daily',
			'fiaa_cron_post_types'      => $this->postTypeList( $raw['fiaa_cron_post_types'] ?? 'post' ),
			'fiaa_cron_post_statuses'   => $this->postStatusList( $raw['fiaa_cron_post_statuses'] ?? 'draft' ),
			'fiaa_cron_featured_filter' => in_array( $raw['fiaa_cron_featured_filter'] ?? 'missing', array( 'any', 'missing', 'has' ), true )
				? $raw['fiaa_cron_featured_filter']
				: 'missing',
			'fiaa_cron_overwrite'       => ! empty( $raw['fiaa_cron_overwrite'] ),
			'fiaa_cron_fill'            => \SmartImageMatcher\Domain\ArticleProcessor::normalizeFill( $raw['fiaa_cron_fill'] ?? 'both' ),
			'fiaa_manual_post_type'       => $current['fiaa_manual_post_type'],
			'fiaa_manual_post_statuses'   => $current['fiaa_manual_post_statuses'],
			'fiaa_manual_featured_filter' => $current['fiaa_manual_featured_filter'],
			'fiaa_manual_max_posts'       => $current['fiaa_manual_max_posts'],
			'fiaa_manual_overwrite'       => $current['fiaa_manual_overwrite'],

			// Developer.
			'debug_mode'              => ! empty( $raw['debug_mode'] ),
			'delete_on_uninstall'     => ! empty( $raw['delete_on_uninstall'] ),
			// AI controls.
			'ai_alt_text_on_upload'   => ! empty( $raw['ai_alt_text_on_upload'] ),
			'ai_vision_match_enabled' => ! empty( $raw['ai_vision_match_enabled'] ),
			'ai_featured_image_enabled' => ! empty( $raw['ai_featured_image_enabled'] ),
			'ai_image_generation_enabled' => ! empty( $raw['ai_image_generation_enabled'] ),
			'ai_image_model'             => ( static function () use ( $raw ) {
				$id = sanitize_text_field( (string) ( $raw['ai_image_model'] ?? '' ) );
				return \SmartImageMatcher\AI\ImageModelCatalog::isAllowed( $id )
					? $id
					: \SmartImageMatcher\AI\ImageModelCatalog::DEFAULT_MODEL_ID;
			} )(),
			'ai_text_model'              => self::sanitizeTextModelSlug( (string) ( $raw['ai_text_model'] ?? '' ), 'mistralai/mistral-nemo' ),
			'ai_text_model_backup'       => self::sanitizeTextModelSlug( (string) ( $raw['ai_text_model_backup'] ?? '' ), 'meta-llama/llama-3.1-8b-instruct' ),
			'ai_image_subject_gate'      => ! empty( $raw['ai_image_subject_gate'] ),
			'ai_image_style'             => ( static function () use ( $raw ) {
				$style = sanitize_key( (string) ( $raw['ai_image_style'] ?? 'photo' ) );
				return in_array( $style, array( 'photo', 'illustration' ), true ) ? $style : 'photo';
			} )(),
			'ai_image_verify_vision'     => ! empty( $raw['ai_image_verify_vision'] ),
			'ai_image_auto_featured_on_publish' => ! empty( $raw['ai_image_auto_featured_on_publish'] ),
			'ai_image_alt_mode'          => ( static function () use ( $raw ) {
				$mode = sanitize_key( (string) ( $raw['ai_image_alt_mode'] ?? 'keyword' ) );
				return in_array( $mode, array( 'keyword', 'descriptive' ), true ) ? $mode : 'keyword';
			} )(),
			'ai_image_save_prompt_as_description' => ! empty( $raw['ai_image_save_prompt_as_description'] ),
		);
	}

	/**
	 * Allow OpenRouter-style model slugs (provider/model-name).
	 *
	 * @since 3.4.0
	 * @param string $raw     Raw slug.
	 * @param string $default Fallback when the slug is empty after sanitizing.
	 * @return string
	 */
	private static function sanitizeTextModelSlug( string $raw, string $default ): string {
		$raw = strtolower( trim( sanitize_text_field( $raw ) ) );
		$raw = (string) preg_replace( '#[^a-z0-9/._-]#', '', $raw );
		return '' !== $raw ? $raw : $default;
	}

	/**
	 * Sanitize excluded image filenames into a newline-separated list.
	 *
	 * Accepts newlines or commas. Full media URLs keep the filename.
	 * Stores the filename with extension when known (e.g. Types-of-Sparrows.jpg
	 * → types-of-sparrows.jpg) so the list is not confused with post slugs.
	 * Comparison still ignores case, extension, and WordPress size/copy suffixes.
	 *
	 * @since 3.0.9
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public function excludedImageSlugs( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$raw = (string) wp_unslash( $value );
		$raw = str_replace( array( "\r\n", "\r" ), "\n", $raw );
		$parts = preg_split( '/[\n,]+/', $raw );
		if ( ! is_array( $parts ) ) {
			return '';
		}

		$labels = array();
		foreach ( $parts as $part ) {
			$key = $this->peelWpMediaCopySuffix( $this->normalizeImageSlug( (string) $part ) );
			if ( '' === $key ) {
				continue;
			}
			$label = $this->excludedImageDisplayName( (string) $part, $key );
			if ( isset( $labels[ $key ] ) && $this->hasImageExtension( $labels[ $key ] ) && ! $this->hasImageExtension( $label ) ) {
				continue;
			}
			$labels[ $key ] = $label;
		}

		return implode( "\n", array_values( $labels ) );
	}

	/**
	 * Append one filename, slug, or URL to the excluded list.
	 *
	 * @since 3.3.2
	 * @param string $raw New filename, slug, or URL.
	 * @return string Normalized newline-separated list.
	 */
	public function addExcludedImageSlug( string $raw ): string {
		$current = (string) Settings::get( 'fiaa_excluded_image_slugs' );
		return $this->excludedImageSlugs( $current . "\n" . $raw );
	}

	/**
	 * Remove one filename from the blocked list (compared normalized, like matching).
	 *
	 * @since 3.7.0
	 * @param string $raw Filename or slug to unblock.
	 * @return string New stored list.
	 */
	public function removeExcludedImageSlug( string $raw ): string {
		$target = $this->peelWpMediaCopySuffix( $this->normalizeImageSlug( $raw ) );
		$kept   = array();
		foreach ( preg_split( '/\R+/', (string) Settings::get( 'fiaa_excluded_image_slugs' ) ) ?: array() as $line ) {
			if ( '' === trim( (string) $line ) ) {
				continue;
			}
			if ( $this->peelWpMediaCopySuffix( $this->normalizeImageSlug( (string) $line ) ) !== $target ) {
				$kept[] = (string) $line;
			}
		}
		return $this->excludedImageSlugs( implode( "\n", $kept ) );
	}

	/**
	 * Normalize an image filename or slug the same way FIAA compares attachment slugs.
	 *
	 * Takes off the extension and picture sizes ("-300x200"). A size has three digits
	 * or more: "10x42" is a pair of binoculars and "6x6" an elk. Not for post slugs.
	 *
	 * @since 3.0.9
	 * @param string $slug Raw filename or slug.
	 * @return string
	 */
	public function normalizeImageSlug( string $slug ): string {
		$slug = trim( $slug );
		if ( '' === $slug ) {
			return '';
		}

		if ( preg_match( '#^https?://#i', $slug ) ) {
			$path = function_exists( 'wp_parse_url' ) ? wp_parse_url( $slug, PHP_URL_PATH ) : parse_url( $slug, PHP_URL_PATH );
			$slug = is_string( $path ) && '' !== $path ? $path : $slug;
		}

		if ( false !== strpos( $slug, '/' ) || false !== strpos( $slug, '\\' ) ) {
			$slug = str_replace( '\\', '/', $slug );
			$slug = function_exists( 'wp_basename' ) ? wp_basename( $slug ) : basename( $slug );
		}

		$slug = strtolower( $slug );
		$slug = (string) preg_replace( '/\.[a-z0-9]{2,5}$/', '', $slug );
		do {
			$prev = $slug;
			$slug = (string) preg_replace( '/-(?:scaled|\d{3,}x\d{2,})$/', '', $slug );
		} while ( $slug !== $prev && '' !== $slug );
		$slug = (string) preg_replace( '/[^a-z0-9]+/', '-', $slug );
		return trim( $slug, '-' );
	}

	/**
	 * Filename shown in the exclusion list (keeps the extension when known).
	 *
	 * @since 3.4.3
	 * @param string $raw             Raw filename, slug, or URL.
	 * @param string $normalized_slug Attachment-style slug used for matching.
	 * @return string
	 */
	private function excludedImageDisplayName( string $raw, string $normalized_slug ): string {
		$base = $this->basenameKeepingExtension( $raw );
		if ( $this->hasImageExtension( $base ) ) {
			return $this->canonicalizeExcludedFilename( $base );
		}

		$from_media = $this->attachmentFilenameForSlug( $normalized_slug );
		if ( '' !== $from_media ) {
			return $from_media;
		}

		return $normalized_slug;
	}

	/**
	 * Basename from a filename, slug, or URL, keeping any file extension.
	 *
	 * @since 3.4.3
	 * @param string $raw Raw value.
	 * @return string
	 */
	private function basenameKeepingExtension( string $raw ): string {
		$slug = trim( $raw );
		if ( '' === $slug ) {
			return '';
		}

		if ( preg_match( '#^https?://#i', $slug ) ) {
			$path = function_exists( 'wp_parse_url' ) ? wp_parse_url( $slug, PHP_URL_PATH ) : parse_url( $slug, PHP_URL_PATH );
			$slug = is_string( $path ) && '' !== $path ? $path : $slug;
		}

		if ( false !== strpos( $slug, '/' ) || false !== strpos( $slug, '\\' ) ) {
			$slug = str_replace( '\\', '/', $slug );
			$slug = function_exists( 'wp_basename' ) ? wp_basename( $slug ) : basename( $slug );
		}

		return $slug;
	}

	/**
	 * Lowercase filename and strip WordPress size/copy suffixes from the stem.
	 *
	 * @since 3.4.3
	 * @param string $filename Filename with extension.
	 * @return string
	 */
	private function canonicalizeExcludedFilename( string $filename ): string {
		$filename = strtolower( trim( $filename ) );
		if ( ! preg_match( '/\.([a-z0-9]{2,5})$/', $filename, $matches ) ) {
			return $filename;
		}

		$ext  = $matches[1];
		$stem = substr( $filename, 0, - ( strlen( $ext ) + 1 ) );
		do {
			$prev = $stem;
			$stem = (string) preg_replace( '/-(?:scaled|\d+x\d+)$/', '', $stem );
		} while ( $stem !== $prev && '' !== $stem );

		$stem = $this->peelWpMediaCopySuffix( $stem );
		if ( '' === $stem ) {
			return $filename;
		}

		return $stem . '.' . $ext;
	}

	/**
	 * Whether a name still has a common image extension.
	 *
	 * @since 3.4.3
	 * @param string $name Filename or slug.
	 * @return bool
	 */
	private function hasImageExtension( string $name ): bool {
		return (bool) preg_match( '/\.(jpe?g|png|gif|webp|avif|svg|bmp)$/i', $name );
	}

	/**
	 * Look up the media-library filename for an attachment slug.
	 *
	 * @since 3.4.3
	 * @param string $slug Attachment post_name.
	 * @return string Filename with extension, or empty.
	 */
	private function attachmentFilenameForSlug( string $slug ): string {
		if ( '' === $slug || ! function_exists( 'get_posts' ) || ! function_exists( 'get_attached_file' ) ) {
			return '';
		}

		$found = get_posts(
			array(
				'post_type'              => 'attachment',
				'name'                   => $slug,
				'post_status'            => 'inherit',
				'posts_per_page'         => 1,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		if ( empty( $found ) || ! isset( $found[0]->ID ) ) {
			return '';
		}

		$file = get_attached_file( (int) $found[0]->ID );
		if ( ! is_string( $file ) || '' === $file ) {
			return '';
		}

		$base = function_exists( 'wp_basename' ) ? wp_basename( $file ) : basename( $file );
		return $this->canonicalizeExcludedFilename( (string) $base );
	}

	/**
	 * Strip WordPress attachment copy suffixes (-2, -scaled-1) from an image slug.
	 *
	 * Applied to filenames only, never to post permalink slugs (those may
	 * legitimately end in a year or number).
	 *
	 * @since 3.3.3
	 * @param string $slug Already-normalized image slug.
	 * @return string
	 */
	public function peelWpMediaCopySuffix( string $slug ): string {
		$slug = trim( $slug );
		if ( '' === $slug ) {
			return '';
		}

		do {
			$prev = $slug;
			$next = preg_replace( '/-(?:scaled|\d+x\d+|[1-9]\d?)$/', '', $slug );
			$slug = is_string( $next ) ? $next : $slug;
		} while ( $slug !== $prev && '' !== $slug );

		return $slug;
	}

	/**
	 * A normalized image slug without the number a second copy gets ("photo-2", "photo-scaled-1").
	 *
	 * One digit only: "model-29" and "kids-11-12" are names. Unlike
	 * peelWpMediaCopySuffix(), which the blocked list keeps using so that every
	 * copy of a blocked file stays blocked.
	 *
	 * @since 3.7.14
	 * @param string $slug Slug from normalizeImageSlug().
	 * @return string
	 */
	public function withoutCopyNumber( string $slug ): string {
		return (string) preg_replace( '/(?:-(?:scaled|\d{3,}x\d{2,}))+$/', '', (string) preg_replace( '/-[1-9]$/', '', $slug ) );
	}

	/**
	 * Whether a filename, slug, or URL is on the excluded-image list.
	 *
	 * @since 3.3.2
	 * @param string $imageSlug Filename, attachment slug, or URL.
	 * @return bool
	 */
	public function isExcludedImageSlug( string $imageSlug ): bool {
		$normalized = $this->peelWpMediaCopySuffix( $this->normalizeImageSlug( $imageSlug ) );
		if ( '' === $normalized ) {
			return false;
		}

		foreach ( $this->excludedImageSlugList() as $slug ) {
			if ( $slug === $normalized ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Normalized excluded slugs from settings.
	 *
	 * @since 3.3.2
	 * @return string[]
	 */
	public function excludedImageSlugList(): array {
		$raw   = (string) Settings::get( 'fiaa_excluded_image_slugs' );
		$parts = preg_split( '/\R+/', $raw );
		if ( ! is_array( $parts ) ) {
			return array();
		}

		$slugs = array();
		foreach ( $parts as $part ) {
			$slug = $this->peelWpMediaCopySuffix( $this->normalizeImageSlug( (string) $part ) );
			if ( '' === $slug ) {
				continue;
			}
			$slugs[ $slug ] = $slug;
		}

		return array_values( $slugs );
	}

	/**
	 * Sanitize a comma-separated post-type list.
	 *
	 * @since 3.0.0
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public function postTypeList( $value ): string {
		if ( ! is_string( $value ) ) {
			return 'post';
		}
		$types = array_filter(
			array_map( 'sanitize_key', array_map( 'trim', explode( ',', wp_unslash( $value ) ) ) )
		);
		return implode( ',', $types ) ?: 'post';
	}

	/**
	 * Sanitize a post-status list.
	 *
	 * @since 3.0.0
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public function postStatusList( $value ): string {
		if ( is_array( $value ) ) {
			$rawStatuses = $value;
		} elseif ( is_string( $value ) ) {
			$rawStatuses = explode( ',', wp_unslash( $value ) );
		} else {
			return 'draft';
		}

		return PostStatuses::toCsv( $rawStatuses );
	}

	/**
	 * Sanitize manual Run Matcher settings from a REST payload.
	 *
	 * @since 3.0.3
	 * @param array<string, mixed> $raw Raw request body.
	 * @return array<string, mixed>
	 */
	public function sanitizeManualRunSettings( array $raw ): array {
		$postType = sanitize_key( (string) ( $raw['post_type'] ?? 'post' ) );
		if ( ! post_type_exists( $postType ) || 'attachment' === $postType ) {
			$postType = 'post';
		}

		return array(
			'fiaa_manual_post_type'       => $postType,
			'fiaa_manual_post_statuses'   => $this->postStatusList( $raw['post_statuses'] ?? 'publish,draft' ),
			'fiaa_manual_featured_filter' => in_array( $raw['featured_filter'] ?? 'missing', array( 'any', 'missing', 'has' ), true )
				? $raw['featured_filter']
				: 'missing',
			'fiaa_manual_max_posts'       => max( 1, min( 50000, (int) ( $raw['max_posts'] ?? 5000 ) ) ),
			'fiaa_manual_overwrite'       => ! empty( $raw['overwrite'] ),
		);
	}
}
