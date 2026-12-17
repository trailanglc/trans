<?php
/**
 * Bootstrap FakeProvider cho script kiểm thử. Env/hằng TRANS_USE_FAKE_PROVIDER đứng riêng không đủ.
 *
 * @package Trans
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

\Trans\FakeProvider::bootstrap_tests();
