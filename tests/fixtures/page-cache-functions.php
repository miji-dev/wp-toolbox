<?php

declare(strict_types=1);

// Stand-ins for the functions of cache plugins; each only notes that it was called.

function wpo_cache_flush(): void {
	do_action('wptb_test_flushed', __FUNCTION__);
}

function rocket_clean_domain(): void {
	do_action('wptb_test_flushed', __FUNCTION__);
}

function w3tc_flush_posts(): void {
	do_action('wptb_test_flushed', __FUNCTION__);
}

function wp_cache_clear_cache(): void {
	do_action('wptb_test_flushed', __FUNCTION__);
}

function wpfc_clear_all_cache(): void {
	do_action('wptb_test_flushed', __FUNCTION__);
}

function sg_cachepress_purge_cache(): void {
	do_action('wptb_test_flushed', __FUNCTION__);
}
