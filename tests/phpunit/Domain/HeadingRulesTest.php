<?php
/**
 * One-word headings, whole-word phrases, irregular plurals and list numbers (issues 9 to 12).
 *
 * @package SmartImageMatcher\Tests\Domain
 * @since   3.7.14
 */

declare( strict_types=1 );

namespace SmartImageMatcher\Tests\Domain;

use PHPUnit\Framework\TestCase;
use SmartImageMatcher\Domain\ArticleProcessor;
use SmartImageMatcher\Domain\HeadingExtractor;
use SmartImageMatcher\Domain\HeadingMatchGate;
use SmartImageMatcher\Domain\ImageRepository;
use SmartImageMatcher\Domain\Matcher;
use SmartImageMatcher\Domain\MatchRepository;
use SmartImageMatcher\Domain\Normalizer;
use SmartImageMatcher\Domain\RelevanceGuard;
use SmartImageMatcher\FeaturedImages\FeaturedImageService;
use SmartImageMatcher\Insertion\InsertionService;
use SmartImageMatcher\Settings\Settings;

/**
 * Class HeadingRulesTest
 *
 * @since 3.7.14
 */
class HeadingRulesTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['sim_test_options'][ Settings::OPTION ] = array(
			'auto_insert_threshold' => 90,
			'confidence_threshold'  => 70,
			'hierarchy_mode'        => 'all',
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['sim_test_options'][ Settings::OPTION ], $GLOBALS['sim_test_get_post'], $GLOBALS['sim_test_post_meta'][77] );
	}

	private function score( string $heading, string $filename, string $title = '', string $alt = '' ): int {
		$matcher = new Matcher();
		return $matcher->calculateScore( $matcher->extractKeywords( $heading ), compact( 'filename', 'title', 'alt' ) );
	}

	// ---- Issue 10: whole words ----------------------------------------------

	/**
	 * @dataProvider insideLongerWords
	 */
	public function test_a_phrase_never_matches_inside_a_longer_word( string $heading, string $file ): void {
		$this->assertLessThan( 70, $this->score( $heading, $file ) );
	}

	/** @return array<int, array{string, string}> */
	public static function insideLongerWords(): array {
		return array(
			array( 'Black Bear', 'black-bearded-dragon.jpg' ),
			array( 'Black Rat', 'black-rattlesnake.jpg' ),
			array( 'Red Deer', 'injured-deer.jpg' ),
		);
	}

	public function test_title_and_alt_phrases_are_whole_words_too(): void {
		$this->assertLessThan( 70, $this->score( 'Black Bear', 'img-7.jpg', 'Black Bearded Dragon' ) );
		$this->assertLessThan( 70, $this->score( 'Black Bear', 'img-7.jpg', '', 'black bearded dragon' ) );
	}

	/**
	 * @dataProvider phrases
	 */
	public function test_whole_phrases_still_score_full_marks( string $heading, string $file ): void {
		$this->assertSame( 100, $this->score( $heading, $file ) );
	}

	/** @return array<int, array{string, string}> */
	public static function phrases(): array {
		return array(
			array( 'Black Bear', 'black-bear.jpg' ),
			array( 'Black Bear', 'american-black-bear-cub.jpg' ),
			array( 'Red Foxes', 'red-fox.jpg' ),
			array( 'Red Fox', 'red-foxes-playing.jpg' ),
			array( 'Gray Fox', 'grey-fox-at-night.jpg' ),
			array( 'Grey Fox', 'gray-fox-at-night.jpg' ),
		);
	}

	public function test_phrases_work_with_stemming_and_spelling_switched_off(): void {
		$GLOBALS['sim_test_options'][ Settings::OPTION ]['enable_stemming']          = false;
		$GLOBALS['sim_test_options'][ Settings::OPTION ]['enable_spelling_variants'] = false;
		$this->assertSame( 100, $this->score( 'Black Bear', 'black-bear-cub.jpg' ) );
		$this->assertLessThan( 70, $this->score( 'Black Bear', 'black-bearded-dragon.jpg' ) );
	}

	// ---- Issue 11: irregular plurals ----------------------------------------

	/**
	 * @dataProvider plurals
	 */
	public function test_plurals_find_their_singular( string $plural, string $singular ): void {
		$this->assertSame( $singular, Normalizer::stemWord( $plural ) );
		$this->assertSame( $singular, Normalizer::stemWord( $singular ), 'A singular stays as it is.' );
	}

	/** @return array<int, array{string, string}> */
	public static function plurals(): array {
		return array(
			array( 'wolves', 'wolf' ),
			array( 'geese', 'goose' ),
			array( 'mice', 'mouse' ),
			array( 'leaves', 'leaf' ),
			array( 'children', 'child' ),
			array( 'knives', 'knife' ),
			array( 'hooves', 'hoof' ),
			array( 'elves', 'elf' ),
			array( 'scarves', 'scarf' ),
			array( 'doves', 'dove' ),
			array( 'gloves', 'glove' ),
			array( 'caves', 'cave' ),
			array( 'sizes', 'size' ),
			array( 'boxes', 'box' ),
			array( 'churches', 'church' ),
			array( 'babies', 'baby' ),
			array( 'birds', 'bird' ),
			array( 'deer', 'deer' ),
			array( 'species', 'species' ),
		);
	}

	public function test_plural_headings_score_as_their_singular_does(): void {
		$this->assertSame( 100, $this->score( 'Gray Wolves', 'gray-wolf.jpg' ) );
		$this->assertSame( 100, $this->score( 'Canada Geese', 'canada-goose.jpg' ) );
		$this->assertSame( 100, $this->score( 'Mourning Doves', 'mourning-dove.jpg' ) );
	}

	// ---- Issue 12: list numbers ---------------------------------------------

	/**
	 * @dataProvider listNumbers
	 */
	public function test_a_list_number_is_not_a_word_to_match( string $heading ): void {
		$this->assertSame( 100, $this->score( $heading, 'red-fox.jpg' ) );
	}

	/** @return array<int, array{string}> */
	public static function listNumbers(): array {
		return array( array( '9. Red Fox' ), array( '12. Red Fox' ), array( '12) Red Fox' ), array( '#12. Red Fox' ), array( '101. Red Fox' ) );
	}

	public function test_other_numbers_stay(): void {
		$matcher = new Matcher();
		$this->assertContains( '22', $matcher->extractKeywords( '22 Long Rifle' ) );
		$this->assertContains( '1911', $matcher->extractKeywords( '1911. A Classic' ) );
		$this->assertContains( '30', $matcher->extractKeywords( '30.06 Springfield vs 30-30' ) );
	}

	public function test_a_list_number_is_not_a_topic(): void {
		$this->assertFalse( RelevanceGuard::isCertain( '12. Diet', 'Red Fox Facts', array( 'filename' => 'grizzly-bear-diet.jpg' ) ) );
		$this->assertTrue( RelevanceGuard::hasNoTopic( '12. Laws' ) );
		$this->assertSame( array( 'fox' ), RelevanceGuard::sharedTopicTerms( '12. Fox', array( 'filename' => 'fox-12.jpg' ) ) );
	}

	// ---- Issue 9: one-word headings -----------------------------------------

	/**
	 * @dataProvider uncertain
	 */
	public function test_a_one_word_heading_does_not_trust_another_subject( string $article, string $heading, string $file ): void {
		$this->assertFalse( RelevanceGuard::isCertain( $heading, $article, array( 'filename' => $file ) ) );
	}

	/** @return array<int, array{string, string, string}> */
	public static function uncertain(): array {
		return array(
			array( 'Red Fox Facts', 'Diet', 'grizzly-bear-diet.jpg' ),
			array( 'Red Fox Facts', 'Habitat', 'raccoon-habitat.jpg' ),
			array( 'Owning a Raccoon in Ohio', 'Laws', 'ohio-knife-laws.jpg' ),
			array( 'Best States for Raccoons', 'Texas', 'texas-knife-shop.jpg' ),
			array( 'Pistols', '1911', 'IMG_1911.jpg' ),
		);
	}

	/**
	 * @dataProvider certain
	 */
	public function test_a_picture_of_nothing_else_or_of_the_articles_topic_is_trusted( string $article, string $heading, array $image ): void {
		$this->assertTrue( RelevanceGuard::isCertain( $heading, $article, $image ) );
	}

	/** @return array<int, array{string, string, array<string, string>}> */
	public static function certain(): array {
		return array(
			array( 'Animals of Ohio', 'Raccoon', array( 'filename' => 'raccoon.jpg' ) ),
			array( 'Animals of Ohio', 'Raccoons', array( 'filename' => 'raccoon-2-scaled.jpg' ) ),
			array( 'Animals of Ohio', 'Raccoon', array( 'filename' => 'img-7.jpg', 'alt' => 'Raccoon' ) ),
			array( 'Red Fox Facts', 'Diet', array( 'filename' => 'red-fox-diet.jpg' ) ),
			array( 'All About Them red-fox-facts', 'Diet', array( 'filename' => 'fox-diet.jpg' ) ),
			array( 'Anything', 'Red Fox', array( 'filename' => 'red-fox-and-hens.jpg' ) ),
		);
	}

	/**
	 * Run one heading through the processor with real scoring.
	 *
	 * @param array<int, array<string, mixed>> $library Library rows.
	 * @return array{inserted:int[], review:int[]}
	 */
	private function run_heading( string $title, string $slug, string $heading, array $library, ?HeadingMatchGate $gate = null ): array {
		$post             = new \WP_Post();
		$post->ID         = 77;
		$post->post_title = $title;
		$post->post_name  = $slug;
		$GLOBALS['sim_test_get_post'] = static fn() => $post;

		$extractor = $this->createMock( HeadingExtractor::class );
		$extractor->method( 'extract' )->willReturn( array( array( 'heading_hash' => 'h', 'text' => $heading, 'tag' => 'h2', 'level' => 2 ) ) );
		$images = $this->createMock( ImageRepository::class );
		$images->method( 'findCandidates' )->willReturn( $library );
		$images->method( 'metadataFor' )->willReturnCallback( static fn( int $id ) => array_column( $library, null, 'id' )[ $id ] ?? null );

		$out       = array( 'inserted' => array(), 'review' => array() );
		$insertion = $this->createMock( InsertionService::class );
		$insertion->method( 'attachmentIdsInContent' )->willReturn( array() );
		$insertion->method( 'bulkInsert' )->willReturnCallback(
			static function ( int $id, array $rows ) use ( &$out ) {
				$out['inserted'] = array_column( $rows, 'image_id' );
				return true;
			}
		);
		$matches = $this->createMock( MatchRepository::class );
		$matches->method( 'upsertPending' )->willReturnCallback(
			static function ( int $id, string $hash, string $text, string $tag, int $image_id ) use ( &$out ): void {
				$out['review'][] = $image_id;
			}
		);
		$featured = $this->createMock( FeaturedImageService::class );

		( new ArticleProcessor( new Matcher(), $images, $extractor, $insertion, $matches, $featured, null, $gate ) )->process( 77, array( 'fill' => 'headings' ) );
		return $out;
	}

	private function image( int $id, string $file ): array {
		return array( 'id' => $id, 'filename' => $file, 'title' => '', 'alt' => '' );
	}

	public function test_an_uncertain_picture_goes_to_review_not_into_the_article(): void {
		$out = $this->run_heading( 'Red Fox Facts', 'red-fox-facts', 'Diet', array( $this->image( 5, 'grizzly-bear-diet.jpg' ) ) );
		$this->assertSame( array( 'inserted' => array(), 'review' => array( 5 ) ), $out );
	}

	public function test_the_articles_own_topic_wins_over_an_equal_score(): void {
		$out = $this->run_heading( 'Red Fox Facts', 'red-fox-facts', 'Diet', array( $this->image( 5, 'grizzly-bear-diet.jpg' ), $this->image( 6, 'red-fox-diet.jpg' ) ) );
		$this->assertSame( array( 6 ), $out['inserted'] );
	}

	public function test_the_slug_counts_as_the_articles_topic(): void {
		$out = $this->run_heading( 'Everything to Know', 'red-fox-guide', 'Diet', array( $this->image( 6, 'red-fox-diet.jpg' ) ) );
		$this->assertSame( array( 6 ), $out['inserted'] );
	}

	public function test_a_heading_without_a_topic_gets_nothing_uncertain(): void {
		$out = $this->run_heading( 'Best States for Raccoons', 'best-states-for-raccoons', 'Texas', array( $this->image( 5, 'texas-knife-shop.jpg' ) ) );
		$this->assertSame( array( 'inserted' => array(), 'review' => array() ), $out );
	}

	public function test_an_ai_pick_for_a_one_word_heading_is_held_too(): void {
		$gate = new class() implements HeadingMatchGate {
			public function isAvailable(): bool {
				return true;
			}
			public function bestMatch( array $heading, array $exclude_ids = array() ): array {
				return array( 'score' => 97, 'image_id' => 5 );
			}
		};
		$out  = $this->run_heading( 'Red Fox Facts', 'red-fox-facts', 'Diet', array( $this->image( 5, 'grizzly-bear-diet.jpg' ) ), $gate );
		$this->assertSame( array( 'inserted' => array(), 'review' => array( 5 ) ), $out );
	}
}
