<?php
/**
 * Numbers in a filename tell articles apart (issue 8).
 *
 * @package SmartImageMatcher\Tests\FeaturedImages
 * @since   3.7.14
 */

declare( strict_types=1 );

namespace SmartImageMatcher\Tests\FeaturedImages;

use PHPUnit\Framework\TestCase;
use SmartImageMatcher\FeaturedImages\FeaturedImageService;
use SmartImageMatcher\FeaturedImages\SlugMapBuilder;
use SmartImageMatcher\Settings\Sanitizer;

/**
 * Class SlugNumbersTest
 *
 * @since 3.7.14
 */
class SlugNumbersTest extends TestCase {

	private FeaturedImageService $service;

	protected function setUp(): void {
		$this->service = new FeaturedImageService( new SlugMapBuilder() );
		unset( $GLOBALS['sim_test_options']['smart_image_matcher_settings'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['sim_test_options']['smart_image_matcher_settings'] );
	}

	/**
	 * @dataProvider otherArticles
	 */
	public function test_another_number_is_never_assigned_by_itself( string $post, string $file ): void {
		$this->assertFalse( $this->service->isAutoAssignSafePair( $post, $file ) );
		$this->assertNotSame( 'exact', $this->service->scoreSlugMatch( $post, $file )['method'] );
	}

	/** @return array<string, array{string, string}> */
	public static function otherArticles(): array {
		return array(
			'age range'             => array( 'gifts-for-kids-8-10', 'gifts-for-kids-11-12.jpg' ),
			'age range and words'   => array( 'gifts-for-kids-8-10-years-old', 'gifts-for-kids-11.jpg' ),
			'model and words'       => array( 'smith-wesson-model-29-review', 'smith-wesson-model-10.jpg' ),
			'model on the file'     => array( 'smith-wesson-model', 'smith-wesson-model-29.jpg' ),
			'elk score'             => array( 'how-to-score-an-elk-6x6', 'how-to-score-an-elk-5x5.jpg' ),
			'zone'                  => array( 'texas-deer-season-zone-1-map', 'texas-deer-season-zone-2.jpg' ),
			'numbers meet'          => array( 'gifts-for-kids-8-10', 'gifts-for-kids-8.jpg' ),
			'one digit on both'     => array( 'glock-model-1', 'glock-model-2.jpg' ),
			'copy is not a prefix'  => array( 'red-fox-den-facts', 'red-fox-2.jpg' ),
			'binoculars'            => array( 'best-binoculars-8x42', 'best-binoculars-10x42.jpg' ),
		);
	}

	/**
	 * @dataProvider sameArticle
	 */
	public function test_copies_and_resized_files_still_match( string $post, string $file ): void {
		$score = $this->service->scoreSlugMatch( $post, $file );
		$this->assertSame( 100, $score['score'] );
		$this->assertSame( 'exact', $score['method'] );
	}

	/** @return array<string, array{string, string}> */
	public static function sameArticle(): array {
		return array(
			'second copy'         => array( 'red-fox-facts', 'red-fox-facts-2.jpg' ),
			'copy of a scaled'    => array( 'red-fox-facts', 'red-fox-facts-scaled-1.jpg' ),
			'scaled'              => array( 'red-fox-facts', 'red-fox-facts-scaled.jpg' ),
			'thumbnail'           => array( 'red-fox-facts', 'red-fox-facts-300x200.jpg' ),
			'copy of a season'    => array( 'deer-season-in-ohio-2026-27', 'deer-season-in-ohio-2025-26-2.jpg' ),
			'same number'         => array( 'smith-wesson-model-29', 'smith-wesson-model-29.jpg' ),
			'same size in a name' => array( 'how-to-score-an-elk-6x6', 'how-to-score-an-elk-6x6.jpg' ),
		);
	}

	public function test_a_name_ending_in_a_number_is_still_a_prefix_of_more_words(): void {
		$score = $this->service->scoreSlugMatch( 'smith-wesson-model-29-review', 'smith-wesson-model-29.jpg' );
		$this->assertSame( 'prefix', $score['method'] );
	}

	public function test_blocked_filenames_still_block_their_copies(): void {
		$GLOBALS['sim_test_options']['smart_image_matcher_settings'] = array( 'fiaa_excluded_image_slugs' => 'types-of-sparrows.jpg' );
		$sanitizer = new Sanitizer();

		foreach ( array( 'types-of-sparrows-2.jpg', 'types-of-sparrows-12.jpg', 'types-of-sparrows-scaled-1.jpg', 'types-of-sparrows-300x200.jpg' ) as $file ) {
			$this->assertTrue( $sanitizer->isExcludedImageSlug( $file ), $file );
			$this->assertTrue( $this->service->isExcludedImageSlug( $file ), $file );
		}
	}
}
