<?php defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Search index change tracking — queue + state for the index engine (search_index_engine).
 * No rows are written while search_index_engine is none. See Search_engine_resolver::tracked().
 */

/** Process queue rows on the catalog request (keeps Solr live). nada-ai is pull-only. */
$config['search_index_inline_engines'] = array('solr');

/**
 * Where Solr changes are applied:
 *   inline  during the web request that made them (a study's variables too: a large study holds the request)
 *   worker  the web request applies only the cheap ones (publish and other options, deletes); the NADA worker
 *           (cli/worker, install/WORKER_SERVICE.md) indexes studies and their variables. Run the worker with this.
 * With either, a running worker retries the changes that failed.
 */
$config['search_index_processing'] = 'inline';

/** Tries of a failed change before it is left failed (Admin > Search index requeues them), with a growing wait. */
$config['search_index_max_attempts'] = 8;

$config['search_index_queue_default_limit'] = 50;
$config['search_index_queue_max_limit']     = 100;
