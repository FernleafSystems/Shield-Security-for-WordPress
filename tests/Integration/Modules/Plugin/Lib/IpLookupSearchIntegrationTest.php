<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionProcessor;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\InvestigateLookup;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\IpLookupSearch;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SelectSearchData;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * Finding the IP addresses Shield knows from what's typed in a search: a whole or partial address, written as usual
 * or as hex; and a word that happens to be made of hex letters isn't taken for one.
 */
class IpLookupSearchIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'ips' );
		TestDataFactory::createIpRecord( '203.0.113.231' );
		TestDataFactory::createIpRecord( '2001:db8::1' );
	}

	public function test_words_made_of_hex_letters_are_not_looked_up_as_addresses() :void {
		global $wpdb;
		$table = $this->requireController()->db_con->ips->getTableSchema()->table;
		$lookups = 0;
		$count = static function ( $sql ) use ( $table, &$lookups ) {
			$lookups += \strpos( (string)$sql, $table ) === false ? 0 : 1;
			return $sql;
		};
		\add_filter( 'query', $count );
		$wpdb->last_error = '';

		foreach ( [ '2fa', 'cafe', 'add', 'deface' ] as $word ) {
			$this->assertSame( [], ( new IpLookupSearch() )->findMatchingIps( $word ), $word );
		}

		\remove_filter( 'query', $count );
		$this->assertSame( 0, $lookups );
		$this->assertSame( '', $wpdb->last_error );
	}

	public function test_the_search_dialog_answers_only_a_whole_address_however_it_is_written_and_lists_only_so_many() :void {
		$search = new SelectSearchData();
		$this->assertSame( [ '2001:db8::1' ], \array_column( $search->ipResults( '2001:0DB8:0:0:0:0:0:1' ), 'label' ) );
		// A whole address isn't also the start of others: 203.0.113.231 is known, 203.0.113.23 is answered on its own.
		$this->assertSame( [ '203.0.113.23' ], \array_column( $search->ipResults( '203.0.113.23' ), 'label' ) );

		for ( $i = 1; $i <= SelectSearchData::IP_LIMIT + 2; $i++ ) {
			TestDataFactory::createIpRecord( '198.51.100.'.$i );
		}
		$this->assertCount( SelectSearchData::IP_LIMIT, $search->ipResults( '198.51.100' ) );
	}

	/**
	 * The site search and Investigate look up the same way: part of an address typed in capitals finds the address.
	 */
	public function test_both_searches_find_part_of_an_ipv6_address_typed_in_capitals() :void {
		$this->loginAsSecurityAdmin();
		$this->requireController()->this_req->wp_is_ajax = false;

		$this->assertContains( '2001:db8::1', \array_column( ( new SelectSearchData() )->ipResults( '2001:DB8' ), 'label' ) );

		$groups = ( new ActionProcessor() )->processAction( InvestigateLookup::SLUG, [
			'kind'   => 'ip',
			'search' => '2001:DB8',
		] )->payload()[ 'groups' ];
		$this->assertContains( '2001:db8::1', \array_column( $groups[ 0 ][ 'results' ] ?? [], 'value' ) );
	}

	public function test_addresses_are_found_whole_partial_or_in_hex() :void {
		$lookup = new IpLookupSearch();

		$this->assertContains( '203.0.113.231', $lookup->findMatchingIps( '203.0.113' ) );
		$this->assertContains( '203.0.113.231', $lookup->findMatchingIps( 'cb0071e7' ) );
		$this->assertContains( '2001:db8::1', $lookup->findMatchingIps( '2001:db8' ) );
	}
}
