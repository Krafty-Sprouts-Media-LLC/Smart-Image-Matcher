<?php
/**
 * A file with another article's exact name is not assigned by itself (issue 13).
 *
 * @package SmartImageMatcher\Tests\FeaturedImages
 * @since   3.7.14
 */

declare( strict_types=1 );

namespace SmartImageMatcher\Tests\FeaturedImages;

use PHPUnit\Framework\TestCase;
use SmartImageMatcher\Domain\ArticleProcessor;
use SmartImageMatcher\Domain\HeadingExtractor;
use SmartImageMatcher\Domain\ImageRepository;
use SmartImageMatcher\Domain\Matcher;
use SmartImageMatcher\Domain\MatchRepository;
use SmartImageMatcher\FeaturedImages\FeaturedImageService;
use SmartImageMatcher\FeaturedImages\SlugMapBuilder;
use SmartImageMatcher\Insertion\InsertionService;
use SmartImageMatcher\Settings\Settings;

/**
 * Class AnothersExactNameTest
 *
 * @since 3.7.14
 */
class AnothersExactNameTest extends TestCase {

	/** @var mixed */
	private $wpdb;

	protected function setUp(): void {
		$this->wpdb = $GLOBALS['wpdb'];
		$GLOBALS['sim_test_options'][ Settings::OPTION ] = array(
			'auto_insert_threshold' => 90,
			'confidence_threshold'  => 70,
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->wpdb;
		unset( $GLOBALS['sim_test_get_post'], $GLOBALS['sim_test_post_meta'], $GLOBALS['sim_test_options'][ Settings::OPTION ] );
		delete_transient( SlugMapBuilder::CACHE_KEY );
	}

	/**
	 * A site with these live posts and library files.
	 *
	 * @param array<int, string> $posts Post ID => slug.
	 * @param array<string, int> $files Filename => attachment ID.
	 */
	private function site( array $posts, array $files ): FeaturedImageService {
		set_transient( SlugMapBuilder::CACHE_KEY, $files );
		$GLOBALS['sim_test_get_post'] = static function ( $id ) use ( $posts ) {
			$id = $id instanceof \WP_Post ? $id->ID : (int) $id;
			if ( ! isset( $posts[ $id ] ) ) {
				return null;
			}
			$post             = new \WP_Post();
			$post->ID         = $id;
			$post->post_name  = $posts[ $id ];
			$post->post_title = ucwords( str_replace( '-', ' ', $posts[ $id ] ) );
			return $post;
		};
		$GLOBALS['wpdb'] = new class( $posts ) extends \SimTestWpdb {
			public string $posts    = 'wp_posts';
			public string $postmeta = 'wp_postmeta';
			/** @var array<int, string> */
			private array $rows;
			public function __construct( array $rows ) {
				$this->rows = $rows;
			}
			public function esc_like( string $text ): string {
				return $text;
			}
			public function get_col( $query ): array {
				return array();
			}
			public function get_var( $query ) {
				return null;
			}
			public function get_results( $query, $output = null ): array {
				$out = array();
				foreach ( $this->rows as $id => $slug ) {
					$out[] = array( 'ID' => $id, 'post_name' => $slug );
				}
				return $out;
			}
		};
		return new FeaturedImageService( new SlugMapBuilder() );
	}

	public function test_a_prefix_match_is_held_when_another_article_has_the_exact_name(): void {
		$service = $this->site( array( 101 => 'red-fox', 102 => 'red-fox-den-facts' ), array( 'red-fox.jpg' => 901 ) );

		$this->assertTrue( $service->hasAnothersExactName( 901, 102 ) );
		$this->assertFalse( $service->hasAnothersExactName( 901, 101 ), 'It is its own.' );

		$held = $service->assignBestForPost( 102 );
		$this->assertFalse( $held['assigned'] );
		$this->assertTrue( $held['held'] );
		$this->assertSame( 0, FeaturedImageService::getStoredThumbnailId( 102 ) );

		$this->assertTrue( $service->assignBestForPost( 101 )['assigned'] );
		$this->assertSame( 901, FeaturedImageService::getStoredThumbnailId( 101 ) );
	}

	public function test_a_prefix_match_nobody_else_is_named_for_is_assigned(): void {
		$service = $this->site( array( 103 => 'red-fox-den-facts', 104 => 'red-fox-diet' ), array( 'red-fox.jpg' => 902 ) );
		$this->assertTrue( $service->assignBestForPost( 103 )['assigned'] );
	}

	public function test_the_same_article_in_another_year_does_not_hold_it(): void {
		$service = $this->site(
			array( 105 => 'elk-season-in-utah-2025-26', 106 => 'elk-season-in-utah-2026-27' ),
			array( 'elk-season-in-utah.jpg' => 903 )
		);
		$this->assertFalse( $service->hasAnothersExactName( 903, 106 ) );
		$this->assertTrue( $service->assignBestForPost( 106 )['assigned'] );
	}

	public function test_a_run_sends_it_to_review(): void {
		$service = $this->site( array( 107 => 'red-fox', 108 => 'red-fox-den-facts' ), array( 'red-fox.jpg' => 904 ) );

		$matches = $this->createMock( MatchRepository::class );
		$matches->expects( $this->never() )->method( 'markInserted' );
		$matches->expects( $this->once() )->method( 'upsertPending' )->with( 108, 'featured', $this->anything(), 'featured', 904, 96 );

		$processor = new ArticleProcessor(
			new Matcher(),
			$this->createMock( ImageRepository::class ),
			$this->createMock( HeadingExtractor::class ),
			$this->createMock( InsertionService::class ),
			$matches,
			$service
		);
		$result = $processor->process( 108, array( 'fill' => 'featured' ) );

		$this->assertSame( 1, $result['review'] );
		$this->assertSame( 0, FeaturedImageService::getStoredThumbnailId( 108 ) );
	}
}
