<?php defined('BASEPATH') OR exit('No direct script access allowed');

/*
|--------------------------------------------------------------------------
| Database catalog search: paging
|--------------------------------------------------------------------------
|
| The database search (MySQL, SQL Server) pages by number for the first max_offset results; past them it continues by
| cursor (next_cursor/prev_cursor of a result, seek paging: no OFFSET), and a page number past them is
| page_out_of_range. Deep OFFSETs make the database read and sort every skipped row, so crawlers paging far could
| exhaust it. The same contract as the Solr and nada-ai searches: the catalog pager and the API read it unchanged.
| 0 turns the limit off (page by number to the end).
|
| A keyword search sorted by relevance has no cursor (the relevance score is not a stable sort key): it stops at
| max_offset.
|
| 5000: people page through a few pages, then refine the search; deeper numbered pages were asked only by crawlers,
| and the deepest page sets what such a request costs (OFFSET 4,985 at 15 a page). Solr uses 1000 (solr_max_offset).
*/
$config['catalog_db_max_offset'] = 5000;
$config['catalog_db_variables_max_offset'] = 5000;

/*
| Order of a variable browse (variable view without a keyword):
|   study  by study, then variable (index order): no sort, a page costs the same at any depth. The sort chosen in the
|          UI is not applied without a keyword.
|   sort   the sort chosen in the UI (default: study title). The database sorts every published variable for each
|          page, which on a large catalog (millions of variables) costs seconds per request.
| A keyword search always uses the sort chosen in the UI.
*/
$config['catalog_db_variable_browse_order'] = 'study';

/*
| Match counts (found) stop at this many: a count reads at most cap+1 rows, so its cost does not grow with the catalog.
| A result past it has found = the cap and found_is_lower_bound = true (shown as "100,000+"). Study counts are exact
| below it. A variable browse with no filter and no keyword uses the catalog total instead. 0 = exact counts.
*/
$config['catalog_db_count_cap'] = 100000;

/*
| Cached counts, in the file cache (config cache_path, files catalog_db_*):
|   catalog totals (published studies per repository, published variables): catalog_db_totals_cache_seconds;
|   counts of one search (found, counts by dataset type): catalog_db_count_cache_seconds, only when the count took
|   catalog_db_count_cache_min_ms or more (cheap counts are not worth a file each).
| Counts can lag a publish or delete by up to these times. 0 seconds = no cache.
*/
$config['catalog_db_totals_cache_seconds'] = 600;
$config['catalog_db_count_cache_seconds'] = 300;
$config['catalog_db_count_cache_min_ms'] = 100;
