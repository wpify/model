<?php

declare( strict_types=1 );

namespace Wpify\Model\Tests\Integration;

use Wpify\Model\Tests\Support\RecordRepository;
use Wpify\Model\Tests\TestCase;

/** @group ms-required */
class CustomTableMultisiteTest extends TestCase {
	public function test_shared_repository_migrates_each_shop_and_restores_its_schema_context(): void {
		global $wpdb;
		$repo = new RecordRepository();
		$this->manager->register_repository( $repo );
		$repo->migrate();
		$main_table = $repo->prefixed_table_name();
		$site_id = (int) self::factory()->blog->create();
		switch_to_blog( $site_id );
		try {
			delete_option( 'custom_table_wpify_test_records_version' );
			$repo->migrate();
			$record = $repo->create();
			$record->title = 'Other shop';
			$record->code = 'shop-two';
			$repo->save( $record );
			$this->assertNotSame( $main_table, $repo->prefixed_table_name() );
			$this->assertSame( 'Other shop', $repo->get( $record->id )->title );
			$this->assertNotEmpty( get_option( 'custom_table_wpify_test_records_version' ) );
			$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . $repo->prefixed_table_name() );
		} finally {
			restore_current_blog();
			$repo->migrate();
			$this->assertSame( $main_table, $repo->prefixed_table_name() );
			$this->assertSame( array(), $repo->find() );
			$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . $main_table );
		}
	}
}
