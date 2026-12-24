<?php
/**
 * Per-article match / review / generate / skip processor.
 *
 * One WordPress post per call: featured slot (if needed) then headings.
 * Library hits at or above auto-insert are written now. The middle band
 * is parked as pending. Generation runs only when the library would skip
 * and a GenerationFallback adapter is available.
 *
 * @package SmartImageMatcher\Domain
 * @since   3.3.0
 */

declare( strict_types=1 );

namespace SmartImageMatcher\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SmartImageMatcher\FeaturedImages\FeaturedImageService;
use SmartImageMatcher\Insertion\InsertionService;
use SmartImageMatcher\Logging\Logger;
use SmartImageMatcher\Settings\Settings;

/**
 * Class ArticleProcessor
 *
 * @since 3.3.0
 */
class ArticleProcessor {

	/**
	 * Keyword matcher.
	 *
	 * @var Matcher
	 */
	private Matcher $matcher;

	/**
	 * Media candidate lookup.
	 *
	 * @var ImageRepository
	 */
	private ImageRepository $images;

	/**
	 * Heading extractor.
	 *
	 * @var HeadingExtractor
	 */
	private HeadingExtractor $extractor;

	/**
	 * Block/HTML insertion.
	 *
	 * @var InsertionService
	 */
	private InsertionService $insertion;

	/**
	 * Match audit log.
	 *
	 * @var MatchRepository
	 */
	private MatchRepository $matches;

	/**
	 * Featured-image slug scoring.
	 *
	 * @var FeaturedImageService
	 */
	private FeaturedImageService $featured;

	/**
	 * Optional skip-band generation adapter.
	 *
	 * @var GenerationFallback|null
	 */
	private ?GenerationFallback $generation;

	/**
	 * Optional AI heading matcher (takes over when a text provider is connected).
	 *
	 * @var HeadingMatchGate|null
	 */
	private ?HeadingMatchGate $heading_match;

	/**
	 * Optional AI featured matcher (takes over when a text provider is connected).
	 *
	 * @var FeaturedMatchGate|null
	 */
	private ?FeaturedMatchGate $featured_match;

	/**
	 * Featured-slot pick from this run, by post ID: kept out of the body.
	 *
	 * @var array<int, array{score:int, image:int}>
	 */
	private array $featured_pick = array();

	/**
	 * Constructor.
	 *
	 * @since 3.3.0
	 * @param Matcher                 $matcher    Keyword matcher.
	 * @param ImageRepository         $images     Candidate lookup.
	 * @param HeadingExtractor        $extractor  Heading extractor.
	 * @param InsertionService        $insertion  Insertion service.
	 * @param MatchRepository         $matches    Match persistence.
	 * @param FeaturedImageService    $featured   Featured-image service.
	 * @param GenerationFallback|null $generation    Optional generation adapter.
	 * @param HeadingMatchGate|null   $heading_match  Optional AI heading matcher.
	 * @param FeaturedMatchGate|null  $featured_match Optional AI featured matcher.
	 */
	public function __construct(
		Matcher $matcher,
		ImageRepository $images,
		HeadingExtractor $extractor,
		InsertionService $insertion,
		MatchRepository $matches,
		FeaturedImageService $featured,
		?GenerationFallback $generation = null,
		?HeadingMatchGate $heading_match = null,
		?FeaturedMatchGate $featured_match = null
	) {
		$this->matcher        = $matcher;
		$this->images         = $images;
		$this->extractor      = $extractor;
		$this->insertion      = $insertion;
		$this->matches        = $matches;
		$this->featured       = $featured;
		$this->generation     = $generation;
		$this->heading_match  = $heading_match;
		$this->featured_match = $featured_match;
	}

	/**
	 * What a run fills: both (default), featured (featured image only) or headings (article body only).
	 *
	 * @since 3.6.1
	 * @param mixed $fill Raw value.
	 * @return string both|featured|headings
	 */
	public static function normalizeFill( $fill ): string {
		return in_array( $fill, array( 'featured', 'headings' ), true ) ? (string) $fill : 'both';
	}

	/**
	 * Process one post: featured slot then headings.
	 *
	 * @since 3.3.0
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $options {
	 *     @type bool     $overwrite_featured Replace an existing featured image.
	 *     @type int|null $review_min         Optional raised review floor for this job.
	 *     @type string   $fill               both (default) | featured | headings.
	 * }
	 * @return array{inserted:int,review:int,generated:int,skipped:int,has_image:int}
	 */
	public function process( int $post_id, array $options = array() ): array {
		$counts = array(
			'inserted'  => 0,
			'review'    => 0,
			'generated' => 0,
			'skipped'   => 0, // No good match.
			'has_image' => 0, // Heading already had an image.
		);

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			Logger::warn( 'ArticleProcessor: post not found', array( 'post_id' => $post_id ) );
			return $counts;
		}

		if ( IgnoredArticles::isIgnored( $post_id ) ) {
			return $counts;
		}

		// Candidates the state / topic rules drop during this article (shown on Review).
		RelevanceGuard::takeRejectedCount();

		$auto       = (int) Settings::get( 'auto_insert_threshold' );
		$review_min = (int) Settings::get( 'confidence_threshold' );
		if ( isset( $options['review_min'] ) && is_numeric( $options['review_min'] ) ) {
			$job_floor = (int) $options['review_min'];
			if ( $job_floor > $review_min ) {
				$review_min = $job_floor;
			}
		}

		$overwrite    = ! empty( $options['overwrite_featured'] );
		$can_generate = null !== $this->generation && $this->generation->isAvailable();

		$fill = self::normalizeFill( $options['fill'] ?? null );
		if ( 'headings' !== $fill ) {
			$this->processFeatured( $post, $counts, $auto, $review_min, $can_generate, $overwrite );
		}
		if ( 'featured' !== $fill ) {
			$this->processHeadings( $post, $counts, $auto, $review_min, $can_generate );
		}

		update_post_meta( $post_id, RelevanceGuard::META_FILTERED, RelevanceGuard::takeRejectedCount() );

		Logger::info(
			'ArticleProcessor: finished',
			array(
				'post_id'   => $post_id,
				'inserted'  => $counts['inserted'],
				'review'    => $counts['review'],
				'generated' => $counts['generated'],
				'skipped'   => $counts['skipped'],
			)
		);

		return $counts;
	}

	/**
	 * Decide and apply the featured-image slot.
	 *
	 * @param \WP_Post             $post         Post.
	 * @param array<string, int>   $counts       Running counts (by ref).
	 * @param int                  $auto         Auto-insert threshold.
	 * @param int                  $review_min   Review floor.
	 * @param bool                 $can_generate Whether generation is available.
	 * @param bool                 $overwrite    Replace existing featured image.
	 * @return void
	 */
	private function processFeatured( \WP_Post $post, array &$counts, int $auto, int $review_min, bool $can_generate, bool $overwrite ): void {
		if ( ! $this->featured->needsFeaturedImage( (int) $post->ID, $overwrite ) ) {
			$this->matches->clearPendingForHeading( (int) $post->ID, 'featured' );
			return;
		}

		// An exact or prefix filename match is the strongest evidence there is: it decides on
		// its own. The AI is asked only when there is none (it used to override such matches,
		// and a failed or unsure AI call left "deer-hunting-season-in-kentucky.jpg" unassigned).
		$best       = $this->featured->scoreBestForPost( (int) $post->ID );
		$score      = (int) ( $best['score'] ?? 0 );
		$image      = (int) ( $best['attachment_id'] ?? 0 );
		$slug_wins  = $image > 0 && $score >= $auto && $this->featured->isAutoAssignSafeAttachment( (int) $post->ID, $image );
		$use_ai     = ! $slug_wins && null !== $this->featured_match && $this->featured_match->isAvailable();
		if ( $use_ai ) {
			$best  = $this->featured_match->bestMatch( $post );
			$score = (int) ( $best['score'] ?? 0 );
			$image = (int) ( $best['image_id'] ?? 0 );
		}
		// Remembered Reject: an image the user rejected for this featured slot is never offered again.
		if ( $image > 0 && in_array( $image, $this->matches->rejectedImageIds( (int) $post->ID, 'featured' ), true ) ) {
			$score = 0;
			$image = 0;
		}

		// Another article's featured image is never offered as this one's.
		if ( $image > 0 && $this->featured->ownerPostIds( $image, (int) $post->ID, true ) ) {
			$score = 0;
			$image = 0;
		}

		$this->featured_pick[ (int) $post->ID ] = array(
			'score' => $score,
			'image' => $image,
		);

		$action = MatchDecision::decide( $score, $auto, $review_min, $can_generate );

		// Only exact / prefix slug matches go straight onto the post.
		if ( MatchDecision::INSERT === $action && ! $this->featured->isAutoAssignSafeAttachment( (int) $post->ID, $image ) ) {
			$action = MatchDecision::REVIEW;
		}

		// "red-fox.jpg" waits for a person while there is an article "red-fox", whichever runs first.
		if ( MatchDecision::INSERT === $action && $this->featured->hasAnothersExactName( $image, (int) $post->ID ) ) {
			$action = MatchDecision::REVIEW;
		}

		$this->applyOutcome(
			$post,
			$action,
			'featured',
			(string) $post->post_title,
			'featured',
			$image,
			$score,
			$this->featuredSectionText( $post ),
			$counts,
			true,
			$use_ai ? 'ai' : 'slug'
		);
	}

	/**
	 * Decide and apply each heading that still needs an image.
	 *
	 * @param \WP_Post           $post         Post.
	 * @param array<string, int> $counts       Running counts (by ref).
	 * @param int                $auto         Auto-insert threshold.
	 * @param int                $review_min   Review floor.
	 * @param bool               $can_generate Whether generation is available.
	 * @return void
	 */
	private function processHeadings( \WP_Post $post, array &$counts, int $auto, int $review_min, bool $can_generate ): void {
		$headings = $this->extractor->extract( (string) $post->post_content );
		if ( empty( $headings ) ) {
			return;
		}

		$hierarchy = (string) Settings::get( 'hierarchy_mode' );
		$headings  = $this->matcher->filterByHierarchy( $headings, $hierarchy );

		$insertions = array();
		$use_ai     = null !== $this->heading_match && $this->heading_match->isAvailable();
		$used_ids   = $this->insertion->attachmentIdsInContent( (int) $post->ID );

		// Read after processFeatured(): an image assigned as featured in this run counts too.
		$featured_id = FeaturedImageService::getStoredThumbnailId( (int) $post->ID );
		if ( $featured_id > 0 ) {
			$used_ids[ $featured_id ] = $featured_id;
		}

		// Images the user removed from this article's body never go back in.
		foreach ( BodyImageRemover::removedImageIds( (int) $post->ID ) as $removed_id ) {
			$used_ids[ $removed_id ] = $removed_id;
		}

		// No real featured image yet: keep the article's own featured match out of the body,
		// even on a headings-only run, so it can still become the featured image.
		if ( ! FeaturedImageService::hasActionableFeaturedImage( (int) $post->ID ) ) {
			// Reuse the featured slot's pick from this run; look it up only when that slot did not run.
			if ( isset( $this->featured_pick[ (int) $post->ID ] ) ) {
				$reserved_id    = $this->featured_pick[ (int) $post->ID ]['image'];
				$reserved_score = $this->featured_pick[ (int) $post->ID ]['score'];
			} else {
				$reserved       = $this->featured->scoreBestForPost( (int) $post->ID );
				$reserved_id    = (int) ( $reserved['attachment_id'] ?? 0 );
				$reserved_score = (int) ( $reserved['score'] ?? 0 );
			}
			if ( $reserved_id > 0 && $reserved_score >= $review_min ) {
				$used_ids[ $reserved_id ] = $reserved_id;
			}
		}

		foreach ( $headings as $heading ) {
			$hash = (string) ( $heading['heading_hash'] ?? '' );
			if ( '' === $hash ) {
				++$counts['skipped'];
				continue;
			}

			if ( $this->insertion->headingHasFollowingImage( (int) $post->ID, $hash ) ) {
				$this->matches->clearPendingForHeading( (int) $post->ID, $hash );
				++$counts['has_image'];
				continue;
			}

			$heading['context'] = (string) $post->post_title;
			$heading['article'] = $post->post_title . ' ' . $post->post_name; // What the article is about.

			// Remembered Reject: images rejected for this heading are excluded like used ones.
			$exclude = $used_ids;
			foreach ( $this->matches->rejectedImageIds( (int) $post->ID, $hash ) as $rejected_id ) {
				$exclude[ $rejected_id ] = $rejected_id;
			}

			// Never another article's image (its featured image, or a filename made for it):
			// set it aside and take the next best.
			$best = $this->bestHeadingMatch( $heading, $exclude );
			for ( $tries = 0; $tries < 5 && (int) $best['image_id'] > 0; $tries++ ) {
				$taken = (int) $best['image_id'];
				if ( ! $this->featured->ownerPostIds( $taken, (int) $post->ID ) ) {
					break;
				}
				$exclude[ $taken ] = $taken;
				$best              = $this->bestHeadingMatch( $heading, $exclude );
			}
			if ( (int) $best['image_id'] > 0 && $this->featured->ownerPostIds( (int) $best['image_id'], (int) $post->ID ) ) {
				$best = array(
					'score'    => 0,
					'image_id' => 0,
				);
			}
			$score  = (int) $best['score'];
			$image  = (int) $best['image_id'];
			$action = MatchDecision::decide( $score, $auto, $review_min, $can_generate );
			$text   = (string) ( $heading['text'] ?? '' );
			$tag    = (string) ( $heading['tag'] ?? 'h2' );

			// A model score alone never auto-inserts: the filename/title/alt
			// must carry most of the heading's keywords too.
			if ( MatchDecision::INSERT === $action && $use_ai && $this->keywordScore( $heading, $image ) < $review_min ) {
				$action = MatchDecision::REVIEW;
			}

			// "Diet" matches any animal's diet: a one-word heading inserts only an image of
			// nothing else, or of the article's own topic.
			if ( MatchDecision::INSERT === $action && $image > 0 && ! $this->isCertainFor( $heading, $image, $best ) ) {
				$action = MatchDecision::REVIEW;
			}

			if ( MatchDecision::INSERT === $action && $image > 0 ) {
				$used_ids[ $image ] = $image;
				$insertions[]       = array(
					'heading_hash' => $hash,
					'image_id'     => $image,
					'heading_text' => $text,
					'heading_tag'  => $tag,
					'score'        => $score,
				);
				continue;
			}

			if ( MatchDecision::REVIEW === $action && $image > 0 ) {
				$used_ids[ $image ] = $image;
			}

			$this->applyOutcome(
				$post,
				$action,
				$hash,
				$text,
				$tag,
				$image,
				$score,
				$this->headingSectionText( $post, $heading ),
				$counts,
				false,
				$use_ai ? 'ai' : 'keyword'
			);
		}

		if ( empty( $insertions ) ) {
			return;
		}

		$rows = array();
		foreach ( $insertions as $item ) {
			$rows[] = array(
				'heading_hash' => $item['heading_hash'],
				'image_id'     => $item['image_id'],
			);
		}

		$result = $this->insertion->bulkInsert( (int) $post->ID, $rows );
		if ( is_wp_error( $result ) ) {
			Logger::warn(
				'ArticleProcessor: bulk insert failed; parking as review',
				array(
					'post_id' => (int) $post->ID,
					'error'   => $result->get_error_message(),
				)
			);
			foreach ( $insertions as $item ) {
				$this->matches->upsertPending(
					(int) $post->ID,
					$item['heading_hash'],
					$item['heading_text'],
					$item['heading_tag'],
					$item['image_id'],
					$item['score'],
					$use_ai ? 'ai' : 'keyword'
				);
				++$counts['review'];
			}
			return;
		}

		$counts['inserted'] += count( $insertions );
		foreach ( $insertions as $item ) {
			$this->matches->markInserted(
				(int) $post->ID,
				(int) $item['image_id'],
				(string) $item['heading_hash']
			);
		}
	}

	/**
	 * Apply a non-insert outcome (or featured insert).
	 *
	 * @param \WP_Post           $post         Post.
	 * @param string             $action       MatchDecision outcome.
	 * @param string             $heading_hash Heading hash or "featured".
	 * @param string             $heading_text Heading or title.
	 * @param string             $heading_tag  Heading tag or "featured".
	 * @param int                $image_id     Best library attachment ID.
	 * @param int                $score        Best library score.
	 * @param string             $section_text Section excerpt for generation.
	 * @param array<string, int> $counts       Running counts (by ref).
	 * @param bool               $is_featured  Whether this is the featured slot.
	 * @param string             $match_method Optional match method for pending rows.
	 * @return void
	 */
	private function applyOutcome(
		\WP_Post $post,
		string $action,
		string $heading_hash,
		string $heading_text,
		string $heading_tag,
		int $image_id,
		int $score,
		string $section_text,
		array &$counts,
		bool $is_featured,
		string $match_method = ''
	): void {
		if ( '' === $match_method ) {
			$match_method = $is_featured ? 'slug' : 'keyword';
		}

		if ( MatchDecision::INSERT === $action && $is_featured && $image_id > 0 ) {
			FeaturedImageService::setFeaturedImage( (int) $post->ID, $image_id );
			$this->matches->markInserted( (int) $post->ID, $image_id, $heading_hash );
			++$counts['inserted'];
			return;
		}

		if ( MatchDecision::REVIEW === $action && $image_id > 0 ) {
			$this->matches->upsertPending(
				(int) $post->ID,
				$heading_hash,
				$heading_text,
				$heading_tag,
				$image_id,
				$score,
				$match_method
			);
			++$counts['review'];
			return;
		}

		// Not a review outcome any more: drop the stale Review row from an earlier run.
		$this->matches->clearPendingForHeading( (int) $post->ID, $heading_hash );

		if ( MatchDecision::GENERATE === $action ) {
			$ok = null !== $this->generation
				&& $this->generation->enqueue( (int) $post->ID, $heading_hash, $heading_text, $section_text );
			if ( $ok ) {
				++$counts['generated'];
				return;
			}
		}

		++$counts['skipped'];
	}

	/**
	 * Best keyword score for a heading without applying the review floor.
	 *
	 * @param array<string, mixed> $heading     Heading descriptor.
	 * @param array<int, int>      $exclude_ids Attachment IDs already used in this article.
	 * @return array{score:int,image_id:int,certain?:bool}
	 */
	private function bestHeadingMatch( array $heading, array $exclude_ids = array() ): array {
		$skip = array();
		foreach ( $exclude_ids as $exclude_id ) {
			$id = (int) $exclude_id;
			if ( $id > 0 ) {
				$skip[ $id ] = true;
			}
		}

		if ( null !== $this->heading_match && $this->heading_match->isAvailable() ) {
			return $this->heading_match->bestMatch( $heading, array_keys( $skip ) );
		}

		$terms      = $this->matcher->extractKeywords( (string) ( $heading['text'] ?? '' ) );
		$candidates = RelevanceGuard::filter(
			$this->images->findCandidates( $terms ),
			(string) ( $heading['text'] ?? '' ),
			(string) ( $heading['context'] ?? '' )
		);
		$candidates = RelevanceGuard::withoutUnfounded( $candidates, (string) ( $heading['text'] ?? '' ), (string) ( $heading['article'] ?? '' ) );
		$auto       = (int) Settings::get( 'auto_insert_threshold' );
		$best_score = 0;
		$best_id    = 0;
		$best_sure  = false;

		foreach ( $candidates as $image ) {
			$id = (int) ( $image['id'] ?? 0 );
			if ( $id > 0 && isset( $skip[ $id ] ) ) {
				continue;
			}
			$score = $this->matcher->calculateScore( $terms, $image );
			$sure  = $score >= $auto && RelevanceGuard::isCertain( (string) ( $heading['text'] ?? '' ), (string) ( $heading['article'] ?? '' ), $image );
			// An image that may be inserted beats a higher score that may not.
			if ( ( $sure && ! $best_sure ) || ( $sure === $best_sure && $score > $best_score ) ) {
				$best_score = $score;
				$best_id    = $id;
				$best_sure  = $sure;
			}
		}

		return array(
			'score'    => $best_score,
			'image_id' => $best_id,
			'certain'  => $best_sure,
		);
	}

	/**
	 * Whether the heading's words are enough to insert this image (RelevanceGuard::isCertain()).
	 *
	 * @param array<string, mixed> $heading  Heading descriptor.
	 * @param int                  $image_id Attachment ID.
	 * @param array<string, mixed> $best     Result of bestHeadingMatch(); an AI pick has no 'certain'.
	 * @return bool
	 */
	private function isCertainFor( array $heading, int $image_id, array $best ): bool {
		if ( isset( $best['certain'] ) ) {
			return (bool) $best['certain'];
		}
		return RelevanceGuard::isCertain(
			(string) ( $heading['text'] ?? '' ),
			(string) ( $heading['article'] ?? '' ),
			(array) $this->images->metadataFor( $image_id )
		);
	}

	/**
	 * Keyword score of one specific image against a heading.
	 *
	 * @param array<string, mixed> $heading  Heading descriptor.
	 * @param int                  $image_id Attachment ID.
	 * @return int 0 when the image cannot be loaded.
	 */
	private function keywordScore( array $heading, int $image_id ): int {
		$meta = $this->images->metadataFor( $image_id );
		if ( null === $meta ) {
			return 0;
		}
		$terms = $this->matcher->extractKeywords( (string) ( $heading['text'] ?? '' ) );
		return $this->matcher->calculateScore( $terms, $meta );
	}

	/**
	 * Section excerpt for featured generation.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private function featuredSectionText( \WP_Post $post ): string {
		$excerpt = trim( (string) $post->post_excerpt );
		if ( '' !== $excerpt ) {
			return $excerpt;
		}
		return $this->trimWords( wp_strip_all_tags( (string) $post->post_content ), 80 );
	}

	/**
	 * Section excerpt after a heading.
	 *
	 * @param \WP_Post             $post    Post.
	 * @param array<string, mixed> $heading Heading descriptor.
	 * @return string
	 */
	private function headingSectionText( \WP_Post $post, array $heading ): string {
		$plain  = wp_strip_all_tags( (string) $post->post_content );
		$needle = (string) ( $heading['text'] ?? '' );
		if ( '' === $needle ) {
			return $this->trimWords( $plain, 80 );
		}
		$pos = stripos( $plain, $needle );
		if ( false === $pos ) {
			return $this->trimWords( $plain, 80 );
		}
		$after = substr( $plain, $pos + strlen( $needle ) );
		return $this->trimWords( $after, 80 );
	}

	/**
	 * Trim to a word budget without requiring wp_trim_words in unit tests.
	 *
	 * @param string $text  Source text.
	 * @param int    $words Word budget.
	 * @return string
	 */
	private function trimWords( string $text, int $words ): string {
		$text = trim( preg_replace( '/\s+/', ' ', $text ) ?? '' );
		if ( function_exists( 'wp_trim_words' ) ) {
			return wp_trim_words( $text, $words );
		}
		$parts = preg_split( '/\s+/', $text, $words + 1 ) ?: array();
		if ( count( $parts ) > $words ) {
			array_pop( $parts );
		}
		return implode( ' ', $parts );
	}
}
