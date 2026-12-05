<?php defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'libraries/Worker_runner.php';

/**
 * The NADA worker's search index task: applies the search index queue to Solr (Search_index_manager::process_due()):
 * the changes left to the worker (search_index_processing = worker) and retries of failed ones.
 */
class Search_index_worker_task implements Worker_task
{
	public function run(Worker_context $ctx)
	{
		$ci =& get_instance();
		$ci->load->library('search_index_manager');
		return $ci->search_index_manager->process_due($ctx->batch_size(), $ctx);
	}
}
