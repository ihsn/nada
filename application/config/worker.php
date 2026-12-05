<?php defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * The NADA worker (php index.php cli/worker run): one background process for the work a web request should not do.
 * Run it as a service (NSSM on Windows, systemd on Linux) or from cron / Task Scheduler with --once; see
 * install/WORKER_SERVICE.md.
 */

/**
 * Tasks: work the worker looks for every round, in this order. name => library (in application/libraries) that
 * implements Worker_task. A task does a bounded amount of work per call and returns how much it did.
 *   search_index  the search index queue for Solr (search_index_queue): changes not done during the web request
 *                 (search_index_processing = worker), and retries of failed ones
 *   jobs          the one-off jobs in worker_jobs, run by the handlers below
 */
$config['worker_tasks'] = array(
	'search_index' => 'Search_index_worker_task',
	'jobs'         => 'Worker_jobs',
);

/**
 * Job handlers: job_type => library implementing Worker_job_handler. A job is added with
 * $this->worker_jobs->push(job_type, payload); a type with no handler here fails.
 *   solr_index  a Solr reindex (studies, variables, citations, or one study), started from Admin > Solr
 */
$config['worker_job_handlers'] = array(
	'solr_index' => 'Solr_index_job',
);

/** Seconds a worker holds its slot without renewing it; another worker may take over after that. */
$config['worker_lease_seconds'] = 300;

/** Seconds to wait when a round found nothing to do. */
$config['worker_idle_seconds'] = 3;

/**
 * When a running worker exits by itself, so the service manager starts a fresh process (memory, connections):
 * after this many seconds, this many jobs, or this much memory (bytes). 0 = no limit.
 */
$config['worker_max_seconds'] = 3600;
$config['worker_max_jobs']    = 5000;
$config['worker_max_memory']  = 256 * 1024 * 1024;

/** Work items per task call (search index rows, jobs). */
$config['worker_batch_size'] = 50;

/** Jobs: default attempts, and how long finished jobs are kept (days). */
$config['worker_job_max_attempts'] = 5;
$config['worker_jobs_keep_days']   = 7;
