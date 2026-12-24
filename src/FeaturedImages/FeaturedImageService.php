<?php
/**
 * Featured Image Auto-Assigner service.
 *
 * Matches post slugs to attachment filenames and sets featured images.
 * Ported from .legacy/includes/class-sim-featured-image-auto-assigner.php.
 *
 * Free tier:  upload-time auto-assign for post/page (configurable post types).
 * Premium:    scheduled cron run + admin tool + overwrite mode (FiaaCron / FiaaTool).
 *
 * @package SmartImageMatcher\FeaturedImages
 * @since   3.0.0
 */

declare( strict_types=1 );

namespace SmartImageMatcher\FeaturedImages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SmartImageMatcher\Settings\Sanitizer;
use SmartImageMatcher\Settings\Settings;
use SmartImageMatcher\Domain\PostStatuses;
use SmartImageMatcher\Insertion\BlockBuilder;
use SmartImageMatcher\Insertion\InsertionService;
use SmartImageMatcher\Logging\Logger;

/**
 * Class FeaturedImageService
 *
 * @since 3.0.0
 */
class FeaturedImageService {

	/**
	 * Batch size for run() pagination.
	 */
	const DEFAULT_BATCH_SIZE     = 200;
	const MIN_SMART_SCORE        = 70;
	const MIN_SUGGESTION_SCORE   = 70;
	const AMBIGUITY_GAP          = 8;
	const AUTO_ASSIGN_METHODS    = array( 'exact', 'prefix', 'reverse_prefix' );

	/**
	 * @var SlugMapBuilder
	 */
	private SlugMapBuilder $slugMap;

	/**
	 * Request-local cache of normalized excluded image slugs.
	 *
	 * @var string[]|null
	 */
	private ?array $excludedImageSlugsCache = null;

	/**
	 * Constructor.
	 *
	 * @param SlugMapBuilder $slugMap Attachment slug map builder.
	 */
	public function __construct( SlugMapBuilder $slugMap ) {
		$this->slugMap = $slugMap;
	}

	/**
	 * Register hooks.
	 *
	 * @since 3.0.0
	 * @return void
	 */
	public function register(): void {
		add_action( 'add_attachment',    array( $this, 'onImageUpload' ) );
		add_action( 'delete_attachment', array( $this->slugMap, 'clearCache' ) );
		add_action( 'edit_attachment',   array( $this->slugMap, 'clearCache' ) );
	}

	/**
	 * Auto-assign on image upload when the attachment slug matches a post slug.
	 *
	 * Only fires when 'fiaa_auto_assign_on_upload' is enabled.
	 * Only assigns when the target post has no real featured image already set.
	 *
	 * @since 3.0.0
	 * @param int $attachmentId Newly-uploaded attachment ID.
	 * @return void
	 */
	public function onImageUpload( int $attachmentId ): void {
		if ( ! Settings::get( 'fiaa_auto_assign_on_upload' ) ) {
			return;
		}

		if ( ! wp_attachment_is_image( $attachmentId ) ) {
			return;
		}

		// Invalidate the slug map so it reflects this new upload.
		$this->slugMap->clearCache();

		$attachment = get_post( $attachmentId );
		if ( ! $attachment instanceof \WP_Post || empty( $attachment->post_name ) ) {
			return;
		}

		if ( $this->isExcludedImageSlug( (string) $attachment->post_name ) ) {
			return;
		}

		// Determine allowed post types.
		$rawTypes      = (string) Settings::get( 'fiaa_upload_post_types' );
		$allowedTypes  = array_filter( array_map( 'sanitize_key', array_map( 'trim', explode( ',', $rawTypes ) ) ) );
		$supportedTypes = $this->getSupportedPostTypes();
		$allowedTypes   = array_values( array_intersect( $allowedTypes, $supportedTypes ) );

		if ( empty( $allowedTypes ) ) {
			$allowedTypes = array( 'post', 'page' );
		}

		$postIds = $this->getCandidatePostIdsForImageSlug( $attachment->post_name, $allowedTypes );

		foreach ( $postIds as $postId ) {
			if ( $this->hasRealFeaturedImage( $postId ) ) {
				continue;
			}

			$result = $this->assignBestForPost( $postId, false );
			if ( ! empty( $result['assigned'] ) && (int) ( $result['attachment_id'] ?? 0 ) === $attachmentId ) {
				continue;
			}
		}
	}

	/**
	 * Run the slug matcher across all posts of a given type.
	 *
	 * Processes in batches to avoid memory exhaustion on large sites.
	 *
	 * @since 3.0.0
	 * @param string               $postType  Post type slug.
	 * @param bool                 $overwrite Replace existing featured images.
	 * @param array<string, mixed> $args      Optional filters: post_statuses, featured_filter.
	 * @return array<string, mixed>  {matched, skipped, unmatched, total}
	 */
	public function run( string $postType, bool $overwrite = false, array $args = array() ): array {
		$results = array(
			'matched'   => array(),
			'skipped'   => array(),
			'unmatched' => array(),
			'total'     => 0,
		);

		$slugMap        = $this->slugMap->get();
		$batchSize      = (int) apply_filters( 'smart_image_matcher_fiaa_batch_size', self::DEFAULT_BATCH_SIZE ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- smart_image_matcher_ is the project hook prefix.
		$batchSize      = max( 25, min( 1000, $batchSize ) );
		$page           = 1;
		// Published only when the caller asks for it.
		$postStatuses   = $this->sanitizePostStatuses( $args['post_statuses'] ?? array( 'draft', 'pending', 'future' ) );
		$featuredFilter = $this->sanitizeFeaturedFilter( (string) ( $args['featured_filter'] ?? ( $overwrite ? 'any' : 'missing' ) ) );

		do {
			$queryArgs = array(
				'post_type'              => sanitize_key( $postType ),
				'post_status'            => $postStatuses,
				'posts_per_page'         => $batchSize,
				'paged'                  => $page,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			);

			$metaQuery = $this->getFeaturedImageMetaQuery( $featuredFilter );
			if ( ! empty( $metaQuery ) ) {
				$queryArgs['meta_query'] = $metaQuery; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			}

			$batch = get_posts( $queryArgs );

			foreach ( $batch as $postId ) {
				$post = get_post( $postId );
				if ( ! $post instanceof \WP_Post ) {
					continue;
				}

				$results['total']++;
				$slug = $post->post_name;

				if ( empty( $slug ) ) {
					$results['unmatched'][] = array(
						'id'     => $postId,
						'title'  => get_the_title( $postId ),
						'slug'   => '(empty)',
						'reason' => __( 'Post has no slug.', 'smart-image-matcher' ),
					);
					continue;
				}

				if ( ! $overwrite && $this->hasRealFeaturedImage( $postId ) ) {
					$results['skipped'][] = array(
						'id'    => $postId,
						'title' => get_the_title( $postId ),
						'slug'  => $slug,
					);
					continue;
				}

				$result = $this->assignBestForPost( $postId, $overwrite );

				if ( ! empty( $result['assigned'] ) ) {
					$results['matched'][] = array(
						'id'            => $postId,
						'title'         => get_the_title( $postId ),
						'slug'          => $slug,
						'attachment_id' => (int) $result['attachment_id'],
						'image_slug'    => (string) ( $result['image_slug'] ?? '' ),
						'score'         => (int) ( $result['score'] ?? 0 ),
						'method'        => (string) ( $result['method'] ?? '' ),
					);
				} else {
					$results['unmatched'][] = array(
						'id'     => $postId,
						'title'  => get_the_title( $postId ),
						'slug'   => $slug,
						'reason' => (string) ( $result['reason'] ?? __( 'No matching image filename found.', 'smart-image-matcher' ) ),
						'candidates' => $result['candidates'] ?? array(),
					);
				}
			}

			$page++;
		} while ( count( $batch ) === $batchSize );

		return $results;
	}

	/**
	 * Set the featured image for a post and attach the media item.
	 *
	 * @since 3.0.0
	 * @param int $postId       Post ID.
	 * @param int $attachmentId Attachment ID.
	 * @return void
	 */
	public function assignFeaturedImage( int $postId, int $attachmentId ): void {
		if ( $postId <= 0 || $attachmentId <= 0 ) {
			return;
		}

		self::setFeaturedImage( $postId, $attachmentId );

		// Attach the media item to this post so it doesn't appear "(Unattached)".
		$attachment = get_post( $attachmentId );
		if (
			$attachment instanceof \WP_Post
			&& 'attachment' === $attachment->post_type
			&& $postId !== (int) $attachment->post_parent
		) {
			wp_update_post( array(
				'ID'          => $attachmentId,
				'post_parent' => $postId,
			) );
		}
	}

	/**
	 * Set the featured image and take that image out of the article body.
	 *
	 * The featured image already shows above the article, so a copy the plugin
	 * placed under a heading earlier is removed. Images inside a gallery stay.
	 *
	 * @since 3.7.7
	 * @param int $post_id       Post ID.
	 * @param int $attachment_id Attachment ID.
	 * @return bool Whether the featured image is now set.
	 */
	public static function setFeaturedImage( int $post_id, int $attachment_id ): bool {
		if ( $post_id <= 0 || $attachment_id <= 0 ) {
			return false;
		}

		set_post_thumbnail( $post_id, $attachment_id );
		if ( self::getStoredThumbnailId( $post_id ) !== $attachment_id ) {
			return false;
		}

		$removed = ( new InsertionService( new BlockBuilder() ) )->removeImage( $post_id, $attachment_id );
		if ( is_wp_error( $removed ) && 'smart_image_matcher_image_not_in_body' !== $removed->get_error_code() ) {
			Logger::warn(
				'FeaturedImageService: featured image set but not removed from the body',
				array(
					'post_id'  => $post_id,
					'image_id' => $attachment_id,
					'reason'   => $removed->get_error_message(),
				)
			);
		}

		return true;
	}

	/**
	 * Assign the best smart slug match for a post.
	 *
	 * @since 3.0.0
	 * @param int  $postId    Post ID.
	 * @param bool $overwrite Replace existing featured image.
	 * @return array<string, mixed>
	 */
	public function assignBestForPost( int $postId, bool $overwrite = false ): array {
		$post = get_post( $postId );
		if ( ! $post instanceof \WP_Post ) {
			return array(
				'assigned'      => false,
				'attachment_id' => null,
				'reason'        => __( 'Post not found.', 'smart-image-matcher' ),
			);
		}

		if ( ! $overwrite && $this->hasRealFeaturedImage( $postId ) ) {
			return array(
				'assigned'      => false,
				'attachment_id' => null,
				'reason'        => __( 'Post already has a featured image.', 'smart-image-matcher' ),
			);
		}

		$match = $this->findBestMatchForSlug( $post->post_name );

		if ( empty( $match['matched'] ) ) {
			$match['assigned'] = false;
			return $match;
		}

		if ( $this->hasAnothersExactName( (int) $match['attachment_id'], $postId ) ) {
			return array(
				'assigned'      => false,
				'matched'       => false,
				'attachment_id' => null,
				'reason'        => __( 'This image is named exactly for another article; review manually.', 'smart-image-matcher' ),
				'candidates'    => $match['candidates'] ?? array(),
				'held'          => true,
			);
		}

		$this->assignFeaturedImage( $postId, (int) $match['attachment_id'] );

		$match['assigned'] = true;
		return $match;
	}

	/**
	 * Find the best image attachment for a post slug.
	 *
	 * @since 3.0.0
	 * @param string $postSlug Post slug.
	 * @return array<string, mixed>
	 */
	public function findBestMatchForSlug( string $postSlug ): array {
		return $this->selectBestSlugMatch( $postSlug, $this->slugMap->get() );
	}

	/**
	 * Whether an attachment is an exact / prefix slug match for a post.
	 *
	 * Auto-assign gate for every featured path (slug or AI ranked): anything
	 * weaker goes to review, never straight onto the post.
	 *
	 * @since 3.4.8
	 * @param int $post_id       Post ID.
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function isAutoAssignSafeAttachment( int $post_id, int $attachment_id ): bool {
		$post = get_post( $post_id );
		if ( $attachment_id <= 0 || ! $post instanceof \WP_Post || '' === (string) $post->post_name ) {
			return false;
		}

		foreach ( array_keys( $this->slugMap->get(), $attachment_id, false ) as $image_slug ) {
			if ( $this->isAutoAssignSafePair( (string) $post->post_name, (string) $image_slug ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a post slug and image slug are safe to auto-assign under current rules.
	 *
	 * @since 3.0.5
	 * @param string $postSlug  Post slug.
	 * @param string $imageSlug Attachment slug.
	 * @return bool
	 */
	public function isAutoAssignSafePair( string $postSlug, string $imageSlug ): bool {
		if ( $this->isExcludedImageSlug( $imageSlug ) ) {
			return false;
		}

		$score = $this->scoreSlugMatch( $postSlug, $imageSlug );

		return $this->canAutoAssign( $score ) && (int) $score['score'] >= self::MIN_SMART_SCORE;
	}

	/**
	 * Whether an image filename/slug is excluded from FIAA auto-assign.
	 *
	 * @since 3.0.9
	 * @param string $imageSlug Attachment slug or filename.
	 * @return bool
	 */
	public function isExcludedImageSlug( string $imageSlug ): bool {
		$normalized = ( new Sanitizer() )->peelWpMediaCopySuffix( $this->normalizeImageSlug( $imageSlug ) );
		if ( '' === $normalized ) {
			return false;
		}

		if ( null !== $this->excludedImageSlugsCache ) {
			return in_array( $normalized, $this->excludedImageSlugsCache, true );
		}

		return ( new Sanitizer() )->isExcludedImageSlug( $imageSlug );
	}

	/**
	 * A slug with year and season tokens removed ("2026", "2026-27", "2025-2026",
	 * and a consecutive season at the end such as "26-27").
	 *
	 * Only 20xx counts as a year: 19xx numbers are usually models ("1911" pistols,
	 * Winchester "1873") and must not decide a match. A short range only counts at
	 * the end and when the second number is the next year, so "11-12" or "10-20"
	 * stay. Returned unchanged when fewer than two words would be left.
	 *
	 * @since 3.7.9
	 * @since 3.7.13 Only 20xx years; bare consecutive seasons at the end.
	 * @param string $slug Normalized slug.
	 * @return string
	 */
	public static function withoutYears( string $slug ): string {
		$stripped = (string) preg_replace( '/(?<=^|-)20\d{2}(?:-(?:20\d{2}|\d{2}))?(?=-|$)/', '', $slug );
		$stripped = (string) preg_replace_callback(
			'/(?<=^|-)([23]\d)-(\d{2})$/',
			static function ( array $m ): string {
				return ( (int) $m[2] === (int) $m[1] + 1 ) ? '' : $m[0];
			},
			$stripped
		);
		$stripped = trim( (string) preg_replace( '/-{2,}/', '-', $stripped ), '-' );
		return count( array_filter( explode( '-', $stripped ), 'strlen' ) ) >= 2 ? $stripped : $slug;
	}

	/**
	 * Score an image slug against a post slug.
	 *
	 * @since 3.0.0
	 * @param string $postSlug  Post slug.
	 * @param string $imageSlug Image/attachment slug.
	 * @return array<string, mixed>
	 */
	public function scoreSlugMatch( string $postSlug, string $imageSlug ): array {
		$postSlug  = $this->normalizeSlug( $postSlug );
		$imageSlug = $this->normalizeImageSlug( $imageSlug );

		if ( '' === $postSlug || '' === $imageSlug ) {
			return array( 'score' => 0, 'method' => 'empty', 'shared_terms' => 0 );
		}

		if ( $postSlug === $imageSlug ) {
			return array( 'score' => 100, 'method' => 'exact', 'shared_terms' => count( $this->slugTerms( $imageSlug ) ) );
		}

		// Years and seasons never decide a match: "deer-hunting-season-in-kentucky-2026-27"
		// is the same article as "...-2025-26" and as "deer-hunting-season-in-kentucky".
		$imageEndsInNumber = 1 === preg_match( '/-\d+$/', $imageSlug );
		$postSlug          = self::withoutYears( $postSlug );
		$imageSlug         = self::withoutYears( $imageSlug );
		if ( $postSlug === $imageSlug ) {
			return array( 'score' => 100, 'method' => 'exact', 'shared_terms' => count( $this->slugTerms( $imageSlug ) ) );
		}

		// A second copy ("photo-2") is the same image, but only for the article with its exact
		// name: "red-fox-2" is no prefix of "red-fox-den-facts". An article that ends in a
		// number may differ from its neighbours only by it ("model-1", "model-2").
		if ( 1 !== preg_match( '/-\d+$/', $postSlug ) && self::withoutYears( ( new Sanitizer() )->withoutCopyNumber( $imageSlug ) ) === $postSlug ) {
			return array( 'score' => 100, 'method' => 'exact', 'shared_terms' => count( $this->slugTerms( $postSlug ) ) );
		}

		$postTerms  = $this->slugTerms( $postSlug );
		$imageTerms = $this->slugTerms( $imageSlug );

		if ( empty( $postTerms ) || empty( $imageTerms ) ) {
			return array( 'score' => 0, 'method' => 'empty_terms', 'shared_terms' => 0 );
		}

		if ( count( $imageTerms ) < 2 ) {
			return array( 'score' => 0, 'method' => 'too_few_terms', 'shared_terms' => 0 );
		}

		$shared       = array_values( array_intersect( $imageTerms, $postTerms ) );
		$sharedCount  = count( $shared );
		$minimumTerms = min( 2, count( $imageTerms ) );

		if ( $sharedCount < $minimumTerms ) {
			return array( 'score' => 0, 'method' => 'too_few_terms', 'shared_terms' => $sharedCount );
		}

		// Numbers tell articles apart: "kids-8" is not the start of "kids-8-10", and
		// "model-29" is not just more words for "model".
		$numbersDiffer = ( $imageEndsInNumber && 1 === preg_match( '/^' . preg_quote( $imageSlug, '/' ) . '-\d/', $postSlug ) )
			|| 1 === preg_match( '/^' . preg_quote( $postSlug, '/' ) . '-\d/', $imageSlug );
		if ( $numbersDiffer ) {
			return array(
				'score'        => 88,
				'method'       => 'held_terms',
				'shared_terms' => $sharedCount,
			);
		}

		if ( 0 === strpos( $postSlug, $imageSlug . '-' ) ) {
			return array(
				'score'        => 96,
				'method'       => 'prefix',
				'shared_terms' => $sharedCount,
			);
		}

		if ( 0 === strpos( $imageSlug, $postSlug . '-' ) ) {
			return array(
				'score'        => 88,
				'method'       => 'reverse_prefix',
				'shared_terms' => $sharedCount,
			);
		}

		$imageCoverage = $sharedCount / count( $imageTerms );
		$postCoverage  = $sharedCount / count( $postTerms );
		$score         = (int) round( min( 92, ( $imageCoverage * 82 ) + ( $postCoverage * 12 ) ) );

		if ( $imageCoverage < 0.6 ) {
			$score = min( $score, 74 );
		}

		$method = 'token_overlap';
		if ( $this->hasDistinguishingTermConflict( $postTerms, $imageTerms ) ) {
			$method = 'held_terms';
		}

		return array(
			'score'        => $score,
			'method'       => $method,
			'shared_terms' => $sharedCount,
		);
	}

	/**
	 * Explain a post-slug / image-filename comparison in words.
	 *
	 * Used on Review cards to say why a featured suggestion was not assigned
	 * automatically (only exact / prefix filename matches are).
	 *
	 * @since 3.6.2
	 * @param string $postSlug  Post slug.
	 * @param string $imageSlug Image slug or filename without extension.
	 * @return array{auto:bool,method:string,shared:string[],post_only:string[],image_only:string[]}
	 */
	public function explainSlugMatch( string $postSlug, string $imageSlug ): array {
		$score      = $this->scoreSlugMatch( $postSlug, $imageSlug );
		$postTerms  = $this->slugTerms( $postSlug );
		$imageTerms = $this->slugTerms( $this->normalizeImageMatchSlug( $imageSlug ) );

		return array(
			'auto'       => $this->canAutoAssign( $score ),
			'method'     => (string) ( $score['method'] ?? '' ),
			'shared'     => array_values( array_intersect( $postTerms, $imageTerms ) ),
			'post_only'  => array_values( array_diff( $postTerms, $imageTerms ) ),
			'image_only' => array_values( array_diff( $imageTerms, $postTerms ) ),
		);
	}

	/**
	 * Whether two term lists differ on meaningful words on both sides.
	 *
	 * Used to flag "season" vs "regulations" style overlaps for manual review.
	 *
	 * @since 3.0.4
	 * @param string[] $postTerms  Post slug terms.
	 * @param string[] $imageTerms Image slug terms.
	 * @return bool
	 */
	public function hasDistinguishingTermConflict( array $postTerms, array $imageTerms ): bool {
		$postOnly  = array_values( array_diff( $postTerms, $imageTerms ) );
		$imageOnly = array_values( array_diff( $imageTerms, $postTerms ) );

		return ! empty( $postOnly ) && ! empty( $imageOnly );
	}

	// -------------------------------------------------------------------------
	// Featured image presence (stored meta — not filter-injected fallbacks)
	// -------------------------------------------------------------------------

	/**
	 * Stored `_thumbnail_id` from post meta only (bypasses default_post_metadata filters).
	 *
	 * @since 3.2.7
	 * @param int $post_id Post ID.
	 * @return int Attachment ID, or 0 when none is stored.
	 */
	public static function getStoredThumbnailId( int $post_id ): int {
		if ( $post_id <= 0 || ! metadata_exists( 'post', $post_id, '_thumbnail_id' ) ) {
			return 0;
		}

		return max( 0, (int) get_metadata_raw( 'post', $post_id, '_thumbnail_id', true ) );
	}

	/**
	 * Whether the post has a real featured image SIM should not replace with AI bulk generate.
	 *
	 * Ignores filter-injected fallbacks (e.g. KSM Extensions `default_post_metadata`) and
	 * site-wide placeholder attachments assigned as the featured image.
	 *
	 * @since 3.2.7
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function hasActionableFeaturedImage( int $post_id ): bool {
		$thumbnail_id = self::getStoredThumbnailId( $post_id );
		if ( $thumbnail_id <= 0 ) {
			return false;
		}

		if ( self::isKnownPlaceholderFeaturedAttachment( $thumbnail_id, $post_id ) ) {
			return false;
		}

		$attachment = get_post( $thumbnail_id );
		if ( ! $attachment instanceof \WP_Post || 'attachment' !== $attachment->post_type ) {
			return false;
		}

		/**
		 * Filter whether a stored featured image counts as "real" for SIM AI featured generation.
		 *
		 * @since 3.2.7
		 * @param bool $counts   Default true when attachment exists and is not a known placeholder.
		 * @param int  $post_id  Post ID.
		 * @param int  $thumb_id Attachment ID.
		 */
		return (bool) apply_filters( 'sim_post_has_actionable_featured_image', true, $post_id, $thumbnail_id );
	}

	/**
	 * Whether this post should receive a featured-image decision.
	 *
	 * @since 3.3.0
	 * @param int  $post_id   Post ID.
	 * @param bool $overwrite Replace an existing featured image.
	 * @return bool
	 */
	public function needsFeaturedImage( int $post_id, bool $overwrite = false ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		if ( ! post_type_supports( (string) $post->post_type, 'thumbnail' ) ) {
			return false;
		}

		if ( $overwrite ) {
			return true;
		}

		return ! self::hasActionableFeaturedImage( $post_id );
	}

	/**
	 * Best slug-match score for a post. Does not assign.
	 *
	 * Ignores the legacy FIAA auto-assign method gate so MatchDecision owns
	 * insert vs review.
	 *
	 * @since 3.3.0
	 * @param int $post_id Post ID.
	 * @return array{score:int,attachment_id:int}
	 */
	public function scoreBestForPost( int $post_id ): array {
		return $this->scoreBestForPostImpl( $post_id );
	}

	/**
	 * Why an article does or does not get a featured image: the closest image
	 * names and which check stops each one. Read-only.
	 *
	 * @since 3.7.11
	 * @param int        $post_id  Post ID.
	 * @param array<int> $rejected Images rejected for this article's featured slot.
	 * @return array<string, mixed>
	 */
	public function explainForPost( int $post_id, array $rejected = array() ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return array( 'found' => false );
		}

		$slug   = (string) $post->post_name;
		$scored = array();
		foreach ( $this->slugMap->get() as $image_slug => $attachment_id ) {
			$result = $this->scoreSlugMatch( $slug, (string) $image_slug );
			if ( (int) $result['score'] <= 0 ) {
				continue;
			}
			$id = (int) $attachment_id;
			if ( ! isset( $scored[ $id ] ) || (int) $result['score'] > $scored[ $id ]['score'] ) {
				$scored[ $id ] = array(
					'id'     => $id,
					'name'   => (string) $image_slug,
					'score'  => (int) $result['score'],
					'method' => (string) $result['method'],
				);
			}
		}
		usort( $scored, static fn( array $a, array $b ): int => $b['score'] <=> $a['score'] );
		$scored = array_slice( $scored, 0, 6 );

		foreach ( $scored as $i => $row ) {
			$owners = array();
			foreach ( $this->ownerPostIds( $row['id'], $post_id, true ) as $owner ) {
				$owners[] = array(
					'id'    => $owner,
					'title' => html_entity_decode( (string) get_the_title( $owner ), ENT_QUOTES, 'UTF-8' ),
					'slug'  => (string) get_post_field( 'post_name', $owner ),
				);
			}
			$file  = get_attached_file( $row['id'] );
			$stops = array();
			if ( $this->isExcludedImageSlug( $row['name'] ) ) {
				$stops[] = 'blocked';
			}
			if ( in_array( $row['id'], array_map( 'intval', $rejected ), true ) ) {
				$stops[] = 'rejected';
			}
			if ( $owners ) {
				$stops[] = 'other_article';
			}
			if ( ! $this->isAutoAssignSafePair( $slug, $row['name'] ) ) {
				$stops[] = 'not_exact';
			} elseif ( $this->hasAnothersExactName( $row['id'], $post_id ) ) {
				$stops[] = 'other_name';
			}
			$scored[ $i ] = array_merge(
				$row,
				array(
					'file'   => $file ? wp_basename( (string) $file ) : '',
					'thumb'  => (string) wp_get_attachment_image_url( $row['id'], 'thumbnail' ),
					'owners' => $owners,
					'stops'  => $stops,
				)
			);
		}

		$stored = self::getStoredThumbnailId( $post_id );

		return array(
			'found'       => true,
			'id'          => $post_id,
			'title'       => html_entity_decode( (string) get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
			'slug'        => $slug,
			'status'      => (string) $post->post_status,
			'featured_id' => $stored,
			'actionable'  => self::hasActionableFeaturedImage( $post_id ),
			'placeholder' => $stored > 0 && self::isKnownPlaceholderFeaturedAttachment( $stored, $post_id ),
			'ignored'     => \SmartImageMatcher\Domain\IgnoredArticles::isIgnored( $post_id ),
			'map_size'    => count( $this->slugMap->get() ),
			'candidates'  => $scored,
		);
	}

	/**
	 * Best slug-match score for a post (implementation).
	 *
	 * @param int $post_id Post ID.
	 * @return array{score:int,attachment_id:int}
	 */
	private function scoreBestForPostImpl( int $post_id ): array {
		$empty = array(
			'score'         => 0,
			'attachment_id' => 0,
		);

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || empty( $post->post_name ) ) {
			return $empty;
		}

		$slug_map = $this->slugMap->get();
		if ( empty( $slug_map ) ) {
			return $empty;
		}

		$best_score = 0;
		$best_id    = 0;
		$best_len   = 0;

		foreach ( $slug_map as $image_slug => $attachment_id ) {
			if ( $this->isExcludedImageSlug( (string) $image_slug ) ) {
				continue;
			}

			$scored     = $this->scoreSlugMatch( (string) $post->post_name, (string) $image_slug );
			$score      = (int) ( $scored['score'] ?? 0 );
			$match_slug = $this->normalizeImageMatchSlug( (string) $image_slug );
			$match_len  = strlen( $match_slug );
			if ( $score > $best_score || ( $score === $best_score && $score > 0 && $match_len > $best_len ) ) {
				$best_score = $score;
				$best_id    = (int) $attachment_id;
				$best_len   = $match_len;
			}
		}

		return array(
			'score'         => $best_score,
			'attachment_id' => $best_id,
		);
	}

	/**
	 * Meta query for posts without a real featured image.
	 *
	 * Posts whose stored `_thumbnail_id` is a site-wide placeholder (KSM Extensions
	 * fallback, etc.) count as missing, so runs replace the placeholder.
	 *
	 * @since 3.7.6
	 * @return array<int|string, mixed>
	 */
	public static function missingFeaturedMetaQuery(): array {
		$query = array(
			'relation' => 'OR',
			array(
				'key'     => '_thumbnail_id',
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => '_thumbnail_id',
				'value'   => 0,
				'compare' => '<=',
				'type'    => 'NUMERIC',
			),
		);

		/** This filter is documented in isKnownPlaceholderFeaturedAttachment(). */
		$placeholders = apply_filters( 'sim_known_placeholder_featured_attachment_ids', self::knownPlaceholderFeaturedAttachmentIds( 0 ), 0 );
		$placeholders = is_array( $placeholders ) ? array_values( array_filter( array_map( 'intval', $placeholders ) ) ) : array();

		if ( ! empty( $placeholders ) ) {
			$query[] = array(
				'key'     => '_thumbnail_id',
				'value'   => $placeholders,
				'compare' => 'IN',
				'type'    => 'NUMERIC',
			);
		}

		return $query;
	}

	/**
	 * Owners found this request, by "attachment:post".
	 *
	 * @var array<string, int[]>
	 */
	private static array $owner_cache = array();

	/**
	 * Other articles this image belongs to: it is their featured image, or its
	 * filename is an exact or prefix match for their slug (the auto-assign rule).
	 *
	 * Such an image is never inserted into a different article automatically.
	 *
	 * @since 3.7.8
	 * @param int $attachment_id Attachment ID.
	 * @param int  $post_id       The article being filled (never counted as an owner).
	 * @param bool $featured_only Only count articles that use it as their featured image.
	 * @return int[] Up to 3 owner post IDs.
	 */
	public function ownerPostIds( int $attachment_id, int $post_id, bool $featured_only = false ): array {
		$key = $attachment_id . ':' . $post_id . ':' . (int) $featured_only;
		if ( isset( self::$owner_cache[ $key ] ) ) {
			return self::$owner_cache[ $key ];
		}
		if ( $attachment_id <= 0 ) {
			return array();
		}

		global $wpdb;

		$owners = array();

		$post_slug = (string) get_post_field( 'post_name', $post_id );

		// 1) Another article's featured image (site-wide placeholders do not count).
		if ( ! self::isKnownPlaceholderFeaturedAttachment( $attachment_id, $post_id ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			// Only live articles own an image: a trashed one (slug "...__trashed") must not lock it.
			$featured_of = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT pm.post_id FROM {$wpdb->postmeta} pm
					 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					   AND p.post_status IN ('publish','draft','pending','future','private')
					 WHERE pm.meta_key = '_thumbnail_id' AND pm.meta_value = %s AND pm.post_id <> %d
					 LIMIT 3",
					(string) $attachment_id,
					$post_id
				)
			);
			foreach ( (array) $featured_of as $owner ) {
				if ( ! $this->isSameSeries( $post_slug, (string) get_post_field( 'post_name', (int) $owner ) ) ) {
					$owners[ (int) $owner ] = (int) $owner;
				}
			}
		}

		// 2) Filename made for another article (exact or prefix slug match).
		if ( ! $featured_only && count( $owners ) < 3 ) {
			foreach ( array_keys( $this->slugMap->get(), $attachment_id, false ) as $image_slug ) {
				foreach ( $this->postsMatchingImageSlug( (string) $image_slug ) as $owner => $owner_slug ) {
					if ( $owner !== $post_id && ! isset( $owners[ $owner ] ) && ! $this->isSameSeries( $post_slug, $owner_slug ) && $this->isAutoAssignSafePair( $owner_slug, (string) $image_slug ) ) {
						$owners[ $owner ] = $owner;
					}
				}
				if ( count( $owners ) >= 3 ) {
					break;
				}
			}
		}

		self::$owner_cache[ $key ] = array_slice( array_values( $owners ), 0, 3 );
		return self::$owner_cache[ $key ];
	}

	/**
	 * Whether an image has another live article's exact name, and not this one's.
	 *
	 * "red-fox.jpg" is a prefix match for "red-fox-den-facts", but while there is an
	 * article "red-fox" it is never assigned to the other by itself.
	 *
	 * @since 3.7.14
	 * @param int $attachment_id Attachment ID.
	 * @param int $post_id       The article being filled.
	 * @return bool
	 */
	public function hasAnothersExactName( int $attachment_id, int $post_id ): bool {
		$post_slug = (string) get_post_field( 'post_name', $post_id );
		$names     = array_map( 'strval', array_keys( $this->slugMap->get(), $attachment_id, false ) );

		foreach ( $names as $name ) {
			if ( 'exact' === $this->scoreSlugMatch( $post_slug, $name )['method'] ) {
				return false;
			}
		}
		foreach ( $names as $name ) {
			foreach ( $this->postsMatchingImageSlug( $name ) as $other => $other_slug ) {
				if ( $other !== $post_id && 'exact' === $this->scoreSlugMatch( $other_slug, $name )['method'] && ! $this->isSameSeries( $post_slug, $other_slug ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether two slugs are the same article in different years ("...-2025-26" and "...-2026-27").
	 *
	 * @param string $slug  Post slug.
	 * @param string $other Other post slug.
	 * @return bool
	 */
	private function isSameSeries( string $slug, string $other ): bool {
		$series = self::withoutYears( $this->normalizeSlug( $slug ) );
		return '' !== $series && self::withoutYears( $this->normalizeSlug( $other ) ) === $series;
	}

	/**
	 * The names a post may have to match an image: as it is, without a copy number, without years.
	 *
	 * @param string $image_slug Attachment slug or filename.
	 * @return string[]
	 */
	private function imageSlugBases( string $image_slug ): array {
		$slug = $this->normalizeImageSlug( $image_slug );
		$copy = ( new Sanitizer() )->withoutCopyNumber( $slug );
		return array_values( array_unique( array_filter( array( $slug, self::withoutYears( $slug ), $copy, self::withoutYears( $copy ) ), static fn( string $base ): bool => '' !== $base ) ) );
	}

	/**
	 * Posts whose slug equals the image slug, starts with it, or is a leading part of it.
	 *
	 * @param string $image_slug Attachment slug.
	 * @return array<int, string> post ID => post slug.
	 */
	private function postsMatchingImageSlug( string $image_slug ): array {
		global $wpdb;

		$bases = $this->imageSlugBases( $image_slug );
		if ( empty( $bases ) ) {
			return array();
		}

		// "a-b-c-d" also matches posts "a-b-c" (image name = post slug + extra words), min 3 words.
		$parts   = explode( '-', $bases[0] );
		$leading = array();
		for ( $n = count( $parts ) - 1; $n >= 3; $n-- ) {
			$leading[] = implode( '-', array_slice( $parts, 0, $n ) );
		}
		$names = array_values( array_unique( array_merge( $bases, $leading ) ) );
		$likes = array_map( static fn( string $base ): string => $wpdb->esc_like( $base ) . '-%', $bases );
		$like  = implode( ' OR ', array_fill( 0, count( $likes ), 'post_name LIKE %s' ) );
		$in    = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$types = $this->getSupportedPostTypes();
		$tin   = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- post_name is indexed; placeholders built above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_name FROM {$wpdb->posts}
				 WHERE post_type IN ({$tin})
				   AND post_status IN ('publish','draft','pending','future','private')
				   AND ( post_name IN ({$in}) OR {$like} )
				 ORDER BY CHAR_LENGTH(post_name) ASC
				 LIMIT 50",
				array_merge( $types, $names, $likes )
			),
			ARRAY_A
		);
		// phpcs:enable

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['ID'] ] = (string) $row['post_name'];
		}
		return $out;
	}

	/**
	 * Detect site-wide placeholder featured attachments (KSM Extensions fallback, etc.).
	 *
	 * @since 3.2.7
	 * @param int $attachment_id Attachment ID.
	 * @param int $post_id       Post ID.
	 * @return bool
	 */
	public static function isKnownPlaceholderFeaturedAttachment( int $attachment_id, int $post_id ): bool {
		$known = self::knownPlaceholderFeaturedAttachmentIds( $post_id );
		if ( in_array( $attachment_id, $known, true ) ) {
			return true;
		}

		/**
		 * Filter placeholder featured attachment IDs for a post.
		 *
		 * @since 3.2.7
		 * @param int[] $known_ids Known placeholder attachment IDs.
		 * @param int   $post_id   Post ID.
		 */
		$filtered = apply_filters( 'sim_known_placeholder_featured_attachment_ids', $known, $post_id );

		return is_array( $filtered ) && in_array( $attachment_id, array_map( 'intval', $filtered ), true );
	}

	/**
	 * Collect known global placeholder featured-image attachment IDs.
	 *
	 * @since 3.2.7
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	private static function knownPlaceholderFeaturedAttachmentIds( int $post_id ): array {
		$ids = array();

		$ksm = get_option( 'ksm_extensions_featured_image_manager', array() );
		if ( is_array( $ksm ) && ! empty( $ksm['fallback_image_id'] ) ) {
			$ids[] = (int) $ksm['fallback_image_id'];
		}

		/**
		 * KSM Extensions per-post fallback filter (when plugin is active).
		 *
		 * @param int $fallback_id Fallback attachment ID.
		 * @param int $object_id   Post ID.
		 */
		$ksm_filtered = apply_filters( 'KSM_Extensions_featured_image_fallback_id', 0, $post_id );
		if ( $ksm_filtered ) {
			$ids[] = (int) $ksm_filtered;
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Check whether a post has a real stored _thumbnail_id (not just a filter-injected one).
	 *
	 * @since 3.0.0
	 * @param int $postId Post ID.
	 * @return bool
	 */
	private function hasRealFeaturedImage( int $postId ): bool {
		return self::getStoredThumbnailId( $postId ) > 0;
	}

	/**
	 * Select the best slug match from a slug => attachment_id map.
	 *
	 * @since 3.0.0
	 * @param string             $postSlug Post slug.
	 * @param array<string, int> $slugMap  Attachment slug map.
	 * @return array<string, mixed>
	 */
	private function selectBestSlugMatch( string $postSlug, array $slugMap ): array {
		$autoCandidates = array();
		$suggestions    = array();

		foreach ( $slugMap as $imageSlug => $attachmentId ) {
			if ( $this->isExcludedImageSlug( (string) $imageSlug ) ) {
				continue;
			}

			$score = $this->scoreSlugMatch( $postSlug, (string) $imageSlug );
			$entry = array(
				'attachment_id' => (int) $attachmentId,
				'image_slug'    => (string) $imageSlug,
				'score'         => (int) $score['score'],
				'method'        => (string) $score['method'],
				'shared_terms'  => (int) $score['shared_terms'],
			);

			if ( $this->canAutoAssign( $score ) && (int) $score['score'] >= self::MIN_SMART_SCORE ) {
				$autoCandidates[] = $entry;
				continue;
			}

			if ( $this->isSuggestionCandidate( $score ) ) {
				$suggestions[] = $entry;
			}
		}

		if ( empty( $autoCandidates ) ) {
			if ( ! empty( $suggestions ) ) {
				usort(
					$suggestions,
					static fn( $a, $b ) => (int) $b['score'] <=> (int) $a['score']
				);

				return array(
					'matched'       => false,
					'attachment_id' => null,
					'reason'        => $this->getSuggestionHoldReason( $suggestions[0] ),
					'candidates'    => array_slice( $suggestions, 0, 3 ),
					'held'          => true,
				);
			}

			return array(
				'matched'       => false,
				'attachment_id' => null,
				'reason'        => __( 'No matching image filename found.', 'smart-image-matcher' ),
				'candidates'    => array(),
			);
		}

		usort(
			$autoCandidates,
			static function ( $a, $b ) {
				$score = (int) $b['score'] <=> (int) $a['score'];
				if ( 0 !== $score ) {
					return $score;
				}
				return strlen( (string) $b['image_slug'] ) <=> strlen( (string) $a['image_slug'] );
			}
		);

		$best   = $autoCandidates[0];
		$second = $autoCandidates[1] ?? null;

		if (
			null !== $second
			&& (int) $best['score'] < 100
			&& ( (int) $best['score'] - (int) $second['score'] ) < self::AMBIGUITY_GAP
		) {
			return array(
				'matched'       => false,
				'attachment_id' => null,
				'reason'        => __( 'Ambiguous image slug match; review manually.', 'smart-image-matcher' ),
				'candidates'    => array_slice( $autoCandidates, 0, 3 ),
				'held'          => true,
			);
		}

		$best['matched']    = true;
		$best['candidates'] = array_slice( array_merge( $autoCandidates, $suggestions ), 0, 3 );

		return $best;
	}

	/**
	 * Whether a scored slug pair may be auto-assigned.
	 *
	 * Token overlap and distinguishing-term conflicts are never auto-assigned.
	 *
	 * @since 3.0.4
	 * @param array<string, mixed> $score Score payload from scoreSlugMatch().
	 * @return bool
	 */
	private function canAutoAssign( array $score ): bool {
		return in_array( (string) ( $score['method'] ?? '' ), self::AUTO_ASSIGN_METHODS, true );
	}

	/**
	 * Whether a scored slug pair should be surfaced as a manual suggestion.
	 *
	 * @since 3.0.4
	 * @param array<string, mixed> $score Score payload from scoreSlugMatch().
	 * @return bool
	 */
	private function isSuggestionCandidate( array $score ): bool {
		$method = (string) ( $score['method'] ?? '' );

		return in_array( $method, array( 'token_overlap', 'held_terms' ), true )
			&& (int) ( $score['score'] ?? 0 ) >= self::MIN_SUGGESTION_SCORE;
	}

	/**
	 * Human-readable hold reason for suggestion-only matches.
	 *
	 * @since 3.0.4
	 * @param array<string, mixed> $topSuggestion Top suggestion row.
	 * @return string
	 */
	private function getSuggestionHoldReason( array $topSuggestion ): string {
		if ( 'held_terms' === (string) ( $topSuggestion['method'] ?? '' ) ) {
			return __( 'Similar filenames differ on key terms; review manually.', 'smart-image-matcher' );
		}

		return __( 'Similar filename held for review; only exact and prefix matches are auto-assigned.', 'smart-image-matcher' );
	}

	/**
	 * Normalized excluded image slugs from settings.
	 *
	 * @since 3.0.9
	 * @return string[]
	 */
	private function getExcludedImageSlugs(): array {
		if ( null !== $this->excludedImageSlugsCache ) {
			return $this->excludedImageSlugsCache;
		}

		$raw   = (string) Settings::get( 'fiaa_excluded_image_slugs' );
		$parts = preg_split( '/\R+/', $raw );
		if ( ! is_array( $parts ) ) {
			$this->excludedImageSlugsCache = array();
			return $this->excludedImageSlugsCache;
		}

		$slugs = array();
		foreach ( $parts as $part ) {
			$slug = ( new Sanitizer() )->peelWpMediaCopySuffix( $this->normalizeImageSlug( (string) $part ) );
			if ( '' === $slug ) {
				continue;
			}
			$slugs[ $slug ] = $slug;
		}

		$this->excludedImageSlugsCache = array_values( $slugs );
		return $this->excludedImageSlugsCache;
	}

	/**
	 * Normalize a post slug. Every number stays: "6x6" is part of the name.
	 *
	 * @since 3.0.0
	 * @since 3.7.14 No longer takes sizes off a post slug.
	 * @param string $slug Raw slug.
	 * @return string
	 */
	private function normalizeSlug( string $slug ): string {
		return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $slug ) ), '-' );
	}

	/**
	 * Normalize an attachment slug or filename (extension and size taken off, numbers kept).
	 *
	 * @since 3.7.14
	 * @param string $slug Raw image slug or filename.
	 * @return string
	 */
	private function normalizeImageSlug( string $slug ): string {
		return ( new Sanitizer() )->normalizeImageSlug( $slug );
	}

	/**
	 * Normalize an attachment slug for featured matching (strips -2 / -scaled-1).
	 *
	 * @since 3.3.3
	 * @param string $slug Raw image slug or filename.
	 * @return string
	 */
	private function normalizeImageMatchSlug( string $slug ): string {
		return ( new Sanitizer() )->withoutCopyNumber( $this->normalizeImageSlug( $slug ) );
	}

	/**
	 * Convert a slug into meaningful terms.
	 *
	 * @since 3.0.0
	 * @param string $slug Slug.
	 * @return string[]
	 */
	private function slugTerms( string $slug ): array {
		$words = preg_split( '/-+/', $this->normalizeSlug( $slug ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $words ) {
			return array();
		}

		$stopWords = array(
			'a', 'an', 'and', 'are', 'as', 'at', 'be', 'by', 'can', 'do', 'does',
			'every', 'for', 'from', 'had', 'has', 'have', 'how', 'in', 'is', 'it',
			'know', 'may', 'must', 'of', 'on', 'or', 'should', 'that', 'the',
			'these', 'this', 'those', 'to', 'was', 'what', 'when', 'where', 'who',
			'why', 'will', 'with', 'would', 'you', 'your',
		);

		return array_values(
			array_unique(
				array_filter(
					$words,
					static fn( $word ) => strlen( $word ) > 1 && ! in_array( $word, $stopWords, true )
				)
			)
		);
	}

	/**
	 * Get posts whose slug could plausibly match a newly-uploaded image slug.
	 *
	 * @since 3.0.0
	 * @param string   $imageSlug    Attachment slug.
	 * @param string[] $allowedTypes Allowed post types.
	 * @return int[]
	 */
	private function getCandidatePostIdsForImageSlug( string $imageSlug, array $allowedTypes ): array {
		global $wpdb;

		$bases = $this->imageSlugBases( $imageSlug );
		if ( empty( $bases ) || empty( $allowedTypes ) ) {
			return array();
		}

		$typePlaceholders = implode( ', ', array_fill( 0, count( $allowedTypes ), '%s' ) );
		$queryStatuses    = PostStatuses::sanitizeList( array( 'publish', 'draft', 'pending', 'future', 'private' ) );
		$statusPlaceholders = implode( ', ', array_fill( 0, count( $queryStatuses ), '%s' ) );
		$slugWhere        = array();
		$slugArgs         = array();
		foreach ( $bases as $base ) {
			$slugWhere[] = 'post_name = %s OR post_name LIKE %s';
			array_push( $slugArgs, $base, $wpdb->esc_like( $base ) . '-%' );
		}
		$slugWhere = implode( ' OR ', $slugWhere );
		$args      = array_merge( $allowedTypes, $queryStatuses, $slugArgs );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$query = "SELECT ID
				 FROM {$wpdb->posts}
				 WHERE post_type IN ({$typePlaceholders})
				   AND post_status IN ({$statusPlaceholders})
				   AND ({$slugWhere})
				 ORDER BY ID DESC
				 LIMIT 50";

		$ids = $wpdb->get_col(
			$wpdb->prepare( $query, ...$args )
		);
		// phpcs:enable

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Return public post types excluding attachment.
	 *
	 * @since 3.0.0
	 * @return string[]
	 */
	private function getSupportedPostTypes(): array {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		return array_values( $types );
	}

	/**
	 * Sanitize post statuses used by batch queries.
	 *
	 * @since 3.0.0
	 * @param mixed $statuses Raw statuses.
	 * @return string[]
	 */
	private function sanitizePostStatuses( $statuses ): array {
		if ( is_string( $statuses ) ) {
			$statuses = explode( ',', $statuses );
		}

		if ( ! is_array( $statuses ) ) {
			$statuses = array();
		}

		return PostStatuses::sanitizeList( $statuses );
	}

	/**
	 * Sanitize featured image filter values.
	 *
	 * @since 3.0.0
	 * @param string $filter Raw filter.
	 * @return string
	 */
	private function sanitizeFeaturedFilter( string $filter ): string {
		return in_array( $filter, array( 'any', 'missing', 'has' ), true ) ? $filter : 'missing';
	}

	/**
	 * Build meta query for featured image state filters.
	 *
	 * @since 3.0.0
	 * @param string $filter Featured filter.
	 * @return array<int|string, mixed>
	 */
	private function getFeaturedImageMetaQuery( string $filter ): array {
		if ( 'missing' === $filter ) {
			return self::missingFeaturedMetaQuery();
		}

		if ( 'has' === $filter ) {
			return array(
				array(
					'key'     => '_thumbnail_id',
					'value'   => 0,
					'compare' => '>',
					'type'    => 'NUMERIC',
				),
			);
		}

		return array();
	}
}
