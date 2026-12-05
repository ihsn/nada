# The NADA worker

The NADA worker is a single background process for work that should not run inside a web request. It currently does two
things:

- **search_index**: applies the Solr search index changes that web requests left for it (study and variable
  indexing), and retries changes that failed, for example while Solr was down.
- **jobs**: runs one-off jobs from the `worker_jobs` table. The handlers are listed in `application/config/worker.php`
  (`worker_job_handlers`). The first is `solr_index`: a full Solr reindex started from Admin > Solr or the command
  line (section 6). Later heavy tasks will be added the same way.

Only one worker runs at a time. The worker holds a slot (`worker_state`, row `main`) and renews a lease on it. A second
worker started at the same time exits with code 3. If a worker dies, the next one takes over once the lease has run out
(5 minutes by default).

You need the worker if you set `search_index_processing = worker`, or to reindex Solr in the background. With the
default `inline` processing, Solr indexing still happens during the web request. A running worker still retries failed
changes, so it is useful with `inline` too.

## 1. Create the tables

Run the migrations on an existing site. They create `worker_state` and `worker_jobs` and can be run more than once.

```
php index.php cli/migrate latest
```

New installations get both tables from `install/schema.mysql.sql` or `install/schema.sqlsrv.sql`.

## 2. Try it from the command line

Run these commands from the NADA folder, the one that contains `index.php`:

```
php index.php cli/worker run --once     # do everything that is due, then exit
php index.php cli/worker status         # the slot, the search index queue, the jobs
```

## 3. Run it as a service

Run the worker as the same user as the web server (for example `www-data`, or the IIS application pool identity), so it
can read and write the same files.

The worker exits on its own after an hour, 5,000 items or 256 MB of memory (`worker_max_seconds`, `worker_max_jobs`,
`worker_max_memory`), so that it starts again with fresh memory and connections. Set the service manager to **always
restart** it.

### Linux: systemd

`/etc/systemd/system/nada-worker.service`:

```
[Unit]
Description=NADA worker
After=network.target mysql.service

[Service]
User=www-data
WorkingDirectory=/var/www/nada
ExecStart=/usr/bin/php index.php cli/worker run
Restart=always
RestartSec=5
KillSignal=SIGTERM
TimeoutStopSec=60

[Install]
WantedBy=multi-user.target
```

```
sudo systemctl daemon-reload
sudo systemctl enable --now nada-worker
sudo systemctl status nada-worker
journalctl -u nada-worker -f      # its output
```

When the worker receives SIGTERM, it finishes its current round, releases the slot and exits. This needs the PHP
`pcntl` extension, which the CLI has on most Linux builds. Without `pcntl`, use `cli/worker stop` (see section 4).

### Windows: NSSM

[NSSM](https://nssm.cc) runs a command as a Windows service. In an administrator prompt:

```
nssm install NADAWorker "C:\php\php.exe" "index.php cli/worker run"
nssm set NADAWorker AppDirectory "C:\inetpub\wwwroot\nada"
nssm set NADAWorker AppExit Default Restart
nssm set NADAWorker AppRestartDelay 5000
nssm set NADAWorker AppStdout "C:\inetpub\wwwroot\nada\logs\worker.log"
nssm set NADAWorker AppStderr "C:\inetpub\wwwroot\nada\logs\worker.log"
nssm set NADAWorker AppRotateFiles 1
nssm set NADAWorker AppRotateBytes 10485760
nssm set NADAWorker AppStopMethodConsole 30000
nssm start NADAWorker
```

Set the service's log-on account (`nssm edit NADAWorker`, Log on tab) to an account that can read the NADA folder and
write to its `logs`, `datafiles` and cache folders. When the service stops, NSSM sends Ctrl+C first, and the worker
exits cleanly.

### No service: cron or Task Scheduler

If you can't install a service, run the worker on a schedule with `--once`. It does what is due and exits. If the
previous run is still working, the new one exits at once (code 3), so runs never overlap.

```
# crontab of the web server user: every minute
* * * * * cd /var/www/nada && php index.php cli/worker run --once --max-time=3000 >> logs/worker.log 2>&1
```

On Windows, create a Task Scheduler task that runs every minute. Set the program to `C:\php\php.exe`, the arguments to
`index.php cli/worker run --once --max-time=3000`, and "Start in" to the NADA folder. In the task's settings, choose "If
the task is already running: Do not start a new instance".

With a schedule, indexing starts up to a minute after the change.

## 4. Commands

| Command | What it does |
|---|---|
| `cli/worker run` | Work until stopped. |
| `cli/worker run --once` | Work until nothing is due, then exit. |
| `cli/worker run --max-time=SECONDS --max-jobs=N` | Exit earlier than the configured limits. |
| `cli/worker run --tasks=search_index` | Run only these tasks (comma-separated: `search_index,jobs`). |
| `cli/worker status` | Whether a worker is running, its last heartbeat and last error, the search index queue and the job counts. |
| `cli/worker stop` | Ask the running worker to exit. It notices within a few seconds, on any host. |
| `cli/worker retry_failed` | Put failed jobs back to pending, with their attempt counts reset. |
| `cli/worker solr_index all` | Queue a Solr reindex for the worker: `all`, `studies`, `variables`, `citations`, or `survey SID` (one study and its variables). |
| `cli/worker cancel solr_index` | Cancel the background reindex. |

Exit codes of `run`: 0 when it finished or was stopped, 2 when the tables are missing or an option is wrong, and 3 when
another worker holds the slot.

## 5. Use it for search indexing

In `application/config/search_index.php`:

```php
$config['search_index_processing'] = 'worker';
```

Web requests then apply only the cheap Solr changes, such as publish and unpublish, other study options, and deletes.
The worker indexes the studies and their variables. Changes to the same study are combined, so a study edited several
times is indexed once.

A failed change is tried again after 1, 4, 9 … minutes (at most an hour between tries), up to
`search_index_max_attempts` (8). After that it stays failed until it is requeued from Admin > Search index. While Solr
does not answer, the worker tries nothing and uses up no tries.

Run the worker before you switch to `worker`. Otherwise study indexing waits in the queue.

## 6. Reindex Solr in the background

Admin > Solr can index in two ways:

- **From the browser**, as before: the **Start** button on the Index studies, Index variables, Index by survey and
  Index citations pages. The page sends batch after batch while it stays open.
- **In the background**: the **Run in the background** panel on the same pages (and on the Dashboard, where you can
  choose all, studies, variables or citations). The worker does the work, so you can close the page. The panel shows
  whether the worker runs, the progress of each part against the database count, and errors, and has a **Cancel**
  button. The Dashboard also shows the search index queue (changes from edits) and can retry the failed ones.

The same from the command line:

```
php index.php cli/worker solr_index all        # or studies, variables, citations, or: survey 123
php index.php cli/worker status                # progress
php index.php cli/worker cancel solr_index
```

How a background run works:

- It runs in slices of about 30 seconds (`solr_worker_slice_seconds` in `config/solr.php`). Each slice is a job, and
  continues by ids from where the previous one stopped. If the worker is restarted, at most one slice is done again,
  which is harmless because indexing overwrites documents.
- A cancel takes effect when the running slice ends.
- Each part (studies, variables, citations) is committed when it is finished.
- If Solr does not answer, the slice is tried again after 1, 4, 9 … minutes, up to 5 times. After that the run is
  failed, and you start it again.
- Only one background run at a time. While one is waiting or running, the browser's Start buttons and **Clear index**
  are disabled, and the batch API answers 409, so the same documents are not indexed twice.
- A run doesn't clear the index first. Documents of deleted studies are removed by the search index queue (or
  **Clear index**, then a full run).

Every full reindex records what it did in the search index tracking: the background run, the browser batches, and
`cli/solr index_*`. Studies and citations it indexed are marked indexed in `search_index_state`, and queued changes it
covered are removed from `search_index_queue`. Changes made during the run stay queued. A study whose variables were
not reindexed (a studies-only run) keeps its queued full refresh. A browser pass over all variables isn't recorded,
because the page can't tell that it went through all of them; the background run and `cli/solr index_variables`
from the start are.

The Dashboard's **Index tracking** shows how many studies and citations are recorded as indexed, which are
**missing** (never recorded as indexed) and which are **stale** (deleted from the catalog but still recorded).
**Queue missing and stale** sends just those to the worker.

## 7. After a deploy

The worker loads the PHP code when it starts. **Restart it after updating NADA** so that it runs the new code:

```
sudo systemctl restart nada-worker              # systemd
nssm restart NADAWorker                         # NSSM
php index.php cli/worker stop                   # any host: the service manager starts it again
```

With cron or Task Scheduler, the next run picks up the new code.

## 8. Settings (`application/config/worker.php`)

| Setting | Default | Meaning |
|---|---|---|
| `worker_tasks` | search_index, jobs | Tasks checked each round, in this order. |
| `worker_job_handlers` | solr_index | `job_type => library` implementing `Worker_job_handler`. |
| `worker_lease_seconds` | 300 | How long the slot stays held without renewal; after that another worker may take over. |
| `worker_idle_seconds` | 3 | Wait after a round with nothing to do. |
| `worker_max_seconds` / `worker_max_jobs` / `worker_max_memory` | 3600 / 5000 / 256 MB | When a running worker exits so it can be restarted fresh (0 = no limit). |
| `worker_batch_size` | 50 | Items per task per round. |
| `worker_job_max_attempts` | 5 | Default tries of a job. |
| `worker_jobs_keep_days` | 7 | How long finished jobs are kept. |

In `config/solr.php`: `solr_worker_slice_seconds` (30), the length of a background reindex slice (0 = one batch per
slice).

## 9. Adding a job type (developers)

1. Write a library that implements `Worker_job_handler` (`application/libraries/Worker_runner.php`):

   ```php
   class Example_job implements Worker_job_handler
   {
       public function handle(array $payload, Worker_context $ctx)
       {
           foreach ($payload['ids'] as $id) {
               // ... the work ...
               $ctx->heartbeat('example ' . $id);   // in long loops: keeps the lease
               if ($ctx->should_stop()) { break; }
           }
           return array('done' => count($payload['ids']));   // kept as the job's result
       }
   }
   ```

   A handler that throws an exception is tried again later. For long work, return
   `new Worker_job_continuation($next_payload, $progress)` to queue the next slice as a new job, and call
   `$ctx->progress(array(...))` to show progress while a slice runs (see `Solr_index_job`).

2. Register it in `application/config/worker.php`: `'example' => 'Example_job'`.

3. Queue a job from anywhere:

   ```php
   $this->load->library('worker_jobs');
   $this->worker_jobs->push('example', array('ids' => array(1, 2)), array('dedupe_key' => 'example:1-2'));
   ```

   Options: `priority` (lower runs first), `delay` (seconds), `max_attempts`, and `dedupe_key` (no second pending job
   with the same key).

4. Restart the worker.
