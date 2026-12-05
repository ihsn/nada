<?php if (!defined('BASEPATH')) exit('No direct script access allowed');

use Solarium\Core\Client\Adapter\Curl;
use Symfony\Component\EventDispatcher\EventDispatcher;

if (! class_exists('Catalog_study_sort', false)) {
    require_once APPPATH . 'libraries/Catalog_study_sort.php';
}

if (! class_exists('Catalog_country_resolver', false)) {
    require_once APPPATH . 'libraries/Catalog_country_resolver.php';
}

if (! class_exists('Catalog_filter_guard', false)) {
    require_once APPPATH . 'libraries/Catalog_filter_guard.php';
}

// Search_cursor_exception, Search_page_out_of_range_exception
if (! class_exists('Search_page_out_of_range_exception', false)) {
    require_once APPPATH . 'libraries/Semantic_search_api_exception.php';
}

/**
 * Catalog search implementation for Apache Solr (Solarium client).
 *
 * Public interface mirrors Catalog_search_mysql:
 *   search($limit, $offset)              → study search
 *   vsearch($limit, $offset)             → variable search
 *   v_quick_search($sid, $limit, $offset)→ variable search within one survey
 */
class Catalog_search_solr
{
    var $ci;

    var $study_keywords    = '';
    var $variable_keywords = '';
    var $topics            = array();
    var $countries         = array();
    var $regions           = array();
    var $from              = 0;
    var $to                = 0;
    var $repo              = '';
    var $collections       = array();
    var $type              = array();
    var $dtype             = array();
    var $sid               = '';
    //initialize() only copies params for declared properties — without these the
    //country_iso3, data_class and tag filters were silently dropped before they
    //ever reached a builder
    var $country_iso3      = '';
    var $data_class        = array();
    var $tags              = array();
    var $database          = array(); // timeseries database filter (db_idno values)
    // a next_cursor/prev_cursor of an earlier page of the same search, in place of the offset (see begin_page())
    var $cursor            = '';
    // the sidebar facets to count: {keys: string[], user: string[]} (Catalog_facet_labels::request())
    var $facet_request     = array();
    var $created           = '';
    var $debug             = false;
    var $params            = null;
    var $solr_options      = array();
    var $varcount          = '';

    // Solr field → legacy result key mapping (variables only)
    private $variable_field_map = array(
        'var_label'      => 'labl',
        'var_name'       => 'name',
        'var_question'   => 'qstn',
        'var_categories' => 'catgry',
        'var_survey_id'  => 'sid',
        'var_uid'        => 'uid',
    );

    var $sort_allowed_fields = array(
        'title'      => 'title_sort',
        'nation'     => 'nation_sort',
        'country'    => 'nation_sort',
        'year'       => 'year_start',
        'popularity' => 'total_views',
        'rank'       => 'score',
        'relevance'  => 'score',
    );

    var $sort_allowed_order = array('asc', 'desc');
    var $sort_by    = 'title';
    var $sort_order = 'asc';

    // Allowed field prefixes for field:value query syntax in study search
    private $allowed_search_fields = array(
        'title'       => 'title',
        'nation'      => 'nation',
        'country'     => 'nation',
        'year'        => 'year_start',
        'author'      => 'authoring_entity',
        'abstract'    => 'abstract',
        'keywords'    => 'keywords',
        'methodology' => 'methodology',
        'idno'        => 'idno',
        'type'        => 'dataset_type',
    );

    // Allowed field prefixes for field:value query syntax in variable search
    private $allowed_variable_search_fields = array(
        'var_name'       => 'var_name',
        'var_label'      => 'var_label',
        'var_question'   => 'var_question',
        'var_categories' => 'var_categories',
        'survey_title'   => 'var_study_title',
        'survey_nation'  => 'var_study_nation',
        'survey_year'    => 'year_start',
    );

    // -------------------------------------------------------------------------
    // Constructor / initialisation
    // -------------------------------------------------------------------------

    function __construct($params = array())
    {
        $this->ci = &get_instance();
        $this->ci->config->load('solr');
        $this->ci->load->model('Facet_model');
        $this->user_facets = $this->ci->Facet_model->select_all('user', 1);

        if ($this->ci->config->item('regional_search') == 'yes') {
            $this->sort_by = 'nation';
        }

        $this->solr_options          = $this->ci->config->item('solr_edismax_options');
        $this->solr_variable_options = $this->ci->config->item('solr_edismax_variable_options');

        if ($this->ci->config->item('solr_debug') == true) {
            $this->debug = true;
        }

        // always: initialize() also creates the Solr client, which a search with no parameters needs too
        $this->initialize($params);

        $this->params = $params;
    }

    function initialize($params = array())
    {
        foreach ($params as $key => $val) {
            if (property_exists($this, $key)) {
                $this->$key = $this->validate_parameter($key, $val);
            }
        }
        $this->initialize_solr();
    }

    private function initialize_solr()
    {
        require('vendor/autoload.php');
        $config = array(
            'endpoint' => array(
                'localhost' => array(
                    'host' => $this->ci->config->item('solr_host'),
                    'port' => $this->ci->config->item('solr_port'),
                    'path' => '/',
                    'core' => $this->ci->config->item('solr_collection'),
                ),
            ),
        );
        // a stuck Solr must not hold web requests for long (solr_search_timeout); Solarium's default is 5 seconds
        $adapter = new Curl();
        $timeout = (int) $this->ci->config->item('solr_search_timeout');
        if ($timeout > 0) {
            $adapter->setTimeout($timeout);
        }
        $this->solr_client = new Solarium\Client($adapter, new EventDispatcher(), $config);
        // long filters (the unpublished studies of a variable search, many filter values) go by POST: a GET could
        // pass the URL length IIS and Jetty accept
        $this->solr_client->getPlugin('postbigrequest');
    }

    // -------------------------------------------------------------------------
    // Public search methods
    // -------------------------------------------------------------------------

    // -------------------------------------------------------------------------
    // Solr unavailable: the database search serves (config solr_on_outage)
    // -------------------------------------------------------------------------
    //
    // A Solr that cannot be reached, times out (solr_search_timeout) or answers 404/5xx is an outage: the search is
    // served by the database driver (MySQL or SQL Server) with the same parameters, the result carries
    // search_fallback, and the sidebar shows the database facets (no facet_counts). For solr_outage_retry_seconds
    // the next searches go to the database at once, without waiting on Solr again (a down Solr would otherwise cost
    // every request its connect timeout). A 400 (a bad query or cursor) is not an outage: it is answered as before.
    // A Solr cursor cannot be read by the database: the database serves its first page. The database's own cursors
    // (pages past catalog_db_max_offset) page on while Solr stays down; once Solr is back they are cursor_invalid.

    /** Cache key of the outage flag (per Solr core, see solr_outage()). */
    const OUTAGE_KEY = 'solr_search_outage';

    function search($limit = 15, $offset = 0)
    {
        return $this->with_fallback(
            function () use ($limit, $offset) { return $this->solr_search($limit, $offset); },
            function ($db, $offset) use ($limit) { return $db->search($limit, $offset); },
            $offset
        );
    }

    function vsearch($limit = 15, $offset = 0)
    {
        return $this->with_fallback(
            function () use ($limit, $offset) { return $this->solr_vsearch($limit, $offset); },
            function ($db, $offset) use ($limit) { return $db->vsearch($limit, $offset); },
            $offset
        );
    }

    function v_quick_search($surveyid = null, $limit = 50, $offset = 0)
    {
        return $this->with_fallback(
            function () use ($surveyid, $limit, $offset) { return $this->solr_v_quick_search($surveyid, $limit, $offset); },
            function ($db, $offset) use ($surveyid, $limit) { return $db->v_quick_search($surveyid, $limit, $offset); },
            $offset
        );
    }

    /**
     * Run the Solr search; on an outage (or while one is flagged) run the database search instead.
     *
     * @param callable $solr     the Solr search
     * @param callable $database function ($driver, $offset): the same search on a database driver
     */
    private function with_fallback(callable $solr, callable $database, $offset)
    {
        if ($this->ci->config->item('solr_on_outage') === 'error') {
            return $solr();
        }
        if ($this->solr_outage()) {
            return $this->in_database($database, $offset);
        }
        try {
            return $solr();
        } catch (Solarium\Exception\HttpException $e) {
            $status = (int) $e->getCode();
            // 0: no answer (refused, timed out, DNS); 404: no such core; 5xx: Solr failing
            if ($status !== 0 && $status !== 404 && $status < 500) {
                throw $e;
            }
            $this->solr_outage($e);
            return $this->in_database($database, $offset);
        }
    }

    /**
     * Whether a Solr outage is flagged; with $e, flag one (and log it) for solr_outage_retry_seconds.
     */
    private function solr_outage(?Exception $e = null)
    {
        $this->ci->load->driver('cache', array('adapter' => 'file'));
        $cache = $this->ci->cache->file->is_supported() ? $this->ci->cache->file : null;
        $key = self::OUTAGE_KEY . '_' . substr(md5(implode('|', array(
            $this->ci->config->item('solr_host'),
            $this->ci->config->item('solr_port'),
            $this->ci->config->item('solr_collection'),
        ))), 0, 12);

        if ($e === null) {
            return $cache !== null && $cache->get($key) !== false;
        }
        $ttl = (int) $this->ci->config->item('solr_outage_retry_seconds');
        $ttl = $ttl > 0 ? $ttl : 30;
        log_message('error', sprintf('Solr search failed (HTTP %d: %s); the catalog search uses the database for %d seconds.',
            (int) $e->getCode(), $e->getMessage(), $ttl));
        if ($cache !== null) {
            $cache->save($key, 1, $ttl);
        }
        return true;
    }

    /** The search on the database driver, with the parameters this driver was given. */
    private function in_database(callable $database, $offset)
    {
        if (!class_exists('Catalog_study_idno_lookup', false)) {
            require_once APPPATH . 'libraries/Catalog_study_idno_lookup.php';
        }
        if (!class_exists('Catalog_db_paging', false)) {
            require_once APPPATH . 'libraries/Catalog_db_paging.php';
        }
        $params = is_array($this->params) ? $this->params : array();
        unset($params['search_engine']);
        // the database carries Solr's load: no variable match counts on the cards, the counts by type cached
        $params['search_fallback'] = true;
        if (trim((string) ($params['cursor'] ?? '')) !== '' && !Catalog_db_paging::is_cursor($params['cursor'])) {
            // a Solr cursor: the database cannot read it, it serves its first page
            unset($params['cursor']);
            $offset = 0;
        }

        $result = $database(Catalog_study_idno_lookup::create_driver($params), $offset);
        if (is_array($result)) {
            $result['search_fallback'] = 'The search index is unavailable, so these results come from the catalog database search.';
        }
        return $result;
    }

    private function solr_search($limit = 15, $offset = 0)
    {
        if (!class_exists('Catalog_study_idno_lookup', false)) {
            require_once APPPATH . 'libraries/Catalog_study_idno_lookup.php';
        }
        $params = is_array($this->params) ? $this->params : array();
        $idno_result = Catalog_study_idno_lookup::try_search_from_params($params, $limit, $offset);
        if ($idno_result !== null) {
            return $idno_result;
        }

        $query   = $this->solr_client->createSelect();
        $helper  = $query->getHelper();
        $edismax = $query->getEDisMax();

        // Facet: dataset types — exclude own tag so the type filter doesn't
        // collapse counts for the active type
        $query->getFacetSet()
              ->createFacetField('dataset_types')
              ->setField('dataset_type')
              ->getLocalParameters()->addExcludes(['tag_dataset_type']);

        // Base filters
        $query->createFilterQuery('published')->setQuery('published:1');
        $query->createFilterQuery('doctype')->setQuery('doctype:1');

        // Keywords
        if ($this->study_keywords) {
            $query->setQuery($this->escape_keywords($this->study_keywords, $helper));
        }

        // Filters. A filter a sidebar facet counts carries that facet's tag, so the facet ignores its own selection
        // (see facet_request()).
        $this->apply_filter($query, 'dataset_type', $this->_build_dataset_type_query(), 'tag_dataset_type');
        $this->apply_filter($query, 'countries',    $this->_build_countries_query(), 'f_countries');
        $this->apply_filter($query, 'countries_iso3', $this->_build_countries_iso3_query(), 'f_countries');
        $this->apply_filter($query, 'regions',      $this->_build_regions_query(), 'f_regions');
        $this->apply_filter($query, 'topics',       $this->_build_topics_query());
        $this->apply_filter($query, 'collections',  $this->_build_collections_query(), 'f_collections');
        $this->apply_filter($query, 'dtype',        $this->_build_dtype_query(), 'f_form_ids');
        $this->apply_filter($query, 'data_class',   $this->_build_data_class_query(), 'f_data_class_ids');
        $this->apply_filter($query, 'tags',         $this->_build_tags_query(), 'f_tags');
        $this->apply_filter($query, 'database',     $this->_build_database_query(), 'f_databases');
        $this->apply_filter($query, 'sid',          $this->_build_sid_query());
        $this->apply_filter($query, 'varcount',     $this->_build_varcount_query());
        $this->apply_filter($query, 'created',      $this->_build_created_query());

        if (!empty($this->repo)) {
            $query->createFilterQuery('repo')
                  ->setQuery('repositories:' . $helper->escapeTerm((string)$this->repo));
        }

        $years = $this->_build_years_query();
        if ($years) {
            foreach ($years as $k => $y) {
                $query->createFilterQuery('years' . $k)->setQuery($y)->addTag('f_years');
            }
        }

        // User-defined facets
        foreach ($this->user_facets as $fc) {
            if (array_key_exists($fc['name'], $this->params)) {
                $fq = $this->_build_facet_query('fq_' . $fc['name'], $this->params[$fc['name']]);
                if ($fq) {
                    $query->createFilterQuery('fq_' . $fc['name'])->setQuery($fq)->addTag('f_u_' . $fc['name']);
                }
            }
        }

        $edismax->setQueryFields($this->solr_options['qf']);
        $edismax->setMinimumMatch($this->solr_options['mm']);
        $edismax->setUserFields(implode(' ', array_unique(array_values($this->allowed_search_fields))));
        $this->apply_sorting($query, $this->study_keywords);

        $study_fields = array(
            'id:survey_uid', 'idno', 'doi',
            'type:dataset_type', 'title', 'subtitle', 'nation',
            'abstract',
            'formid', 'form_model', 'repositoryid', 'repo_title',
            'total_views', 'total_downloads', 'link_da',
            'created', 'changed', 'year_start', 'year_end',
            'authoring_entity', 'data_class_id',
            'rank:score', 'thumbnail', 'varcount',
        );
        $query->setFields($study_fields);

        $page = $this->begin_page($query, $limit, $offset);

        // the sidebar facets, and the published studies in scope ('total') with the page: no second request
        $facet_json = $this->facet_json();
        $query->addParam('json.facet', json_encode(($facet_json ?: array()) + array('_total' => $this->total_facet(1))));

        if ($this->debug) {
            $query->getDebug();
        }

        $resultset = $this->select($query, $page, $facet_json !== null);
        $data = $resultset->getData();

        // Dataset type facet counts
        $facet       = $resultset->getFacetSet()->getFacet('dataset_types');
        $type_counts = array();
        if ($facet) {
            foreach ($facet as $value => $count) {
                $type_counts[$value] = $count;
            }
        }
        if (empty($type_counts)) {
            $type_counts = $this->get_dataset_type_counts_from_solr();
        }

        $docs = $this->normalize_docs($data['response']['docs'], $study_fields);

        $result = array(
            'found'                 => $resultset->getNumFound(),
            'total'                 => $this->total_from($data, 1),
            'limit'                 => $limit,
            'offset'                => $page['offset'],
            'rows'                  => $docs,
            'citations'             => $this->fetch_citation_counts($docs),
            'search_counts_by_type' => $type_counts,
        );
        $result += $this->paging_fields($query, $resultset, $page, $limit);

        if ($facet_json !== null && isset($data['facets']) && is_array($data['facets'])) {
            $result['facet_counts'] = $this->facet_counts($data['facets'], $facet_json);
        }

        if ($this->debug) {
            $req = $this->solr_client->createRequest($query);
            $result['debug'] = array(
                'request_uri' => urldecode($req->getUri()),
                'solr_debug'  => $resultset->getDebug(),
                'type_counts' => $type_counts,
            );
        }

        // Enrich results with per-study keyword-match variable counts ("N variables found" badge).
        if ($this->study_keywords && !empty($result['rows'])) {
            $id_list    = array_column($result['rows'], 'id');
            $var_counts = $this->search_variable_counts($id_list, $this->study_keywords);
            foreach ($result['rows'] as &$row) {
                if (isset($var_counts[(int)$row['id']])) {
                    $row['var_found'] = $var_counts[(int)$row['id']];
                }
            }
            unset($row);
        }

        return $result;
    }

    private function solr_vsearch($limit = 15, $offset = 0)
    {
        $query   = $this->solr_client->createSelect();
        $helper  = $query->getHelper();
        $edismax = $query->getEDisMax();

        // the study fields and the file name come from the database (fill_variable_rows())
        $query->setFields(array(
            'var_uid', 'vid', 'fid',
            'var_label', 'var_name', 'var_question',
            'var_survey_id',
        ));

        // Base filter: variables only
        $query->createFilterQuery('doctype')->setQuery('doctype:2');

        // Variables of unpublished studies are not listed (their documents carry no published flag)
        $this->apply_filter($query, 'published', $this->_build_unpublished_variables_query());

        // Keywords — use variable_keywords, not study_keywords
        if ($this->variable_keywords) {
            $query->setQuery($this->escape_keywords($this->variable_keywords, $helper, 'variable'));
        }

        // Filters
        $this->apply_filter($query, 'countries',    $this->_build_countries_query());
        $this->apply_filter($query, 'dtype',        $this->_build_dtype_query());
        $this->apply_filter($query, 'dataset_type', $this->_build_dataset_type_query());
        $this->apply_filter($query, 'collections',  $this->_build_collections_query());

        if (!empty($this->repo)) {
            $query->createFilterQuery('repo')
                  ->setQuery('repositories:' . $helper->escapeTerm((string)$this->repo));
        }

        // the study's data collection years (years, on the study documents), as the study search and the database
        // search: in two steps, as tags
        $years = $this->_build_years_query();
        if ($years) {
            foreach ($years as $k => $y) {
                $this->apply_filter($query, 'years' . $k, $this->variables_of_studies($y));
            }
        }

        // Tags and custom facets are on the study documents only (tags, fq_<name>): the variables of the studies they
        // match, in two steps, without a join (see variables_of_studies())
        $tags = $this->_build_tags_query();
        if ($tags) {
            $this->apply_filter($query, 'tags', $this->variables_of_studies($tags));
        }
        foreach ($this->user_facets as $fc) {
            if (array_key_exists($fc['name'], $this->params)) {
                $fq = $this->_build_facet_query('fq_' . $fc['name'], $this->params[$fc['name']]);
                if ($fq) {
                    $this->apply_filter($query, 'fq_' . $fc['name'], $this->variables_of_studies($fq));
                }
            }
        }

        $edismax->setQueryFields($this->solr_variable_options['qf']);
        $edismax->setMinimumMatch($this->solr_variable_options['mm']);
        $edismax->setUserFields(implode(' ', array_unique(array_values($this->allowed_variable_search_fields))));

        $this->apply_variable_sorting($query, $this->variable_keywords);

        $page      = $this->begin_page($query, $limit, $offset);
        // the published variables in scope ('total') with the page: no second request
        $query->addParam('json.facet', json_encode(array('_total' => $this->total_facet(2))));
        $resultset = $this->select($query, $page);
        $data      = $resultset->getData();
        $docs      = $this->fill_variable_rows($this->map_variable_fields($data['response']['docs']));

        $result = array(
            'found'  => $resultset->getNumFound(),
            'total'  => $this->total_from($data, 2),
            'limit'  => $limit,
            'offset' => $page['offset'],
            'rows'   => $docs,
        );
        $result += $this->paging_fields($query, $resultset, $page, $limit);

        if ($this->debug) {
            $req = $this->solr_client->createRequest($query);
            $result['debug'] = array(
                'request_uri'       => urldecode($req->getUri()),
                'variable_keywords' => $this->variable_keywords,
            );
        }

        return $result;
    }

    /**
     * The variable view's sorts, as the database's (Catalog_search_mysql::vsearch()): name, labl, title, nation.
     * No sort asked: relevance with keywords, the study order without. Equal values keep the variable order (var_uid),
     * then the unique key (cursorMark needs it).
     */
    private function apply_variable_sorting($query, $keywords)
    {
        $fields = array(
            'name'   => 'var_name_sort',
            'labl'   => 'var_label_sort',
            'title'  => 'title_sort',
            'nation' => 'nation_sort',
        );
        $sort_by = strtolower(trim((string) $this->sort_by));
        $dir     = strtolower((string) $this->sort_order) === 'desc' ? $query::SORT_DESC : $query::SORT_ASC;

        // an index built before the name and label sort fields existed cannot sort on them
        if (($sort_by === 'name' || $sort_by === 'labl') && !$this->variable_sort_fields_exist()) {
            $sort_by = 'title';
        }

        if (isset($fields[$sort_by])) {
            $query->addSort($fields[$sort_by], $dir);
        } elseif (trim((string) $keywords) !== '') {
            $query->addSort('score', $query::SORT_DESC);
        } else {
            $query->addSort('var_survey_id', $query::SORT_ASC);
        }
        $query->addSort('var_uid', $query::SORT_ASC);
        $query->addSort('id', $query::SORT_ASC);
    }

    /** Whether the index has var_name_sort and var_label_sort. Checked once, then cached for an hour. */
    private function variable_sort_fields_exist()
    {
        $this->ci->load->driver('cache', array('adapter' => 'file'));
        $cache = $this->ci->cache->file->is_supported() ? $this->ci->cache->file : null;
        $key = 'solr_variable_sort_' . substr(sha1(implode('|', array(
            $this->ci->config->item('solr_host'),
            $this->ci->config->item('solr_port'),
            $this->ci->config->item('solr_collection'),
        ))), 0, 24);
        if ($cache !== null && ($cached = $cache->get($key)) !== false) {
            return $cached === 'yes';
        }

        $probe = $this->solr_client->createSelect();
        $probe->setQuery('doctype:2')->setRows(0);
        $probe->addSort('var_name_sort', $probe::SORT_ASC)->addSort('var_label_sort', $probe::SORT_ASC);
        try {
            $this->solr_client->select($probe);
            $exists = true;
        } catch (Solarium\Exception\HttpException $e) {
            if ($e->getCode() !== 400) {
                throw $e;
            }
            $exists = false;
            log_message('error', 'Solr: var_name_sort / var_label_sort are not in the schema; the variable view sorts by title instead. Update the schema and re-index the variables.');
        }
        if ($cache !== null) {
            $cache->save($key, $exists ? 'yes' : 'no', 3600);
        }
        return $exists;
    }

    /**
     * The variable rows as the database search returns them: Solr finds the variables, the database adds their study
     * (title, idno, nation, years, authoring entity) and file name. Read for the page only, so they are current even
     * when the copy on the variable documents is not.
     */
    private function fill_variable_rows(array $rows)
    {
        if (empty($rows)) {
            return $rows;
        }
        $sids = array_values(array_unique(array_map('intval', array_column($rows, 'sid'))));

        $this->ci->db->select('id, title, idno, nation, year_start, year_end, authoring_entity');
        $this->ci->db->where_in('id', $sids);
        $studies = array();
        foreach ($this->ci->db->get('surveys')->result_array() as $study) {
            $studies[(int) $study['id']] = $study;
        }

        $this->ci->db->select('sid, file_id, file_name');
        $this->ci->db->where_in('sid', $sids);
        $files = array();
        foreach ($this->ci->db->get('data_files')->result_array() as $file) {
            $files[(int) $file['sid'] . '|' . $file['file_id']] = $file['file_name'];
        }

        $out = array();
        foreach ($rows as $row) {
            $sid   = (int) $row['sid'];
            $study = isset($studies[$sid]) ? $studies[$sid] : array();
            $fid   = isset($row['fid']) ? (string) $row['fid'] : '';
            $out[] = array(
                'uid'              => isset($row['uid']) ? (int) $row['uid'] : null,
                'name'             => isset($row['name']) ? $row['name'] : null,
                'labl'             => isset($row['labl']) ? $row['labl'] : null,
                'qstn'             => isset($row['qstn']) ? $row['qstn'] : null,
                'vid'              => isset($row['vid']) ? $row['vid'] : null,
                'fid'              => $fid,
                'file_name'        => isset($files[$sid . '|' . $fid]) ? $files[$sid . '|' . $fid] : null,
                'sid'              => $sid,
                'title'            => isset($study['title']) ? $study['title'] : null,
                'idno'             => isset($study['idno']) ? $study['idno'] : null,
                'nation'           => isset($study['nation']) ? $study['nation'] : null,
                'year_start'       => isset($study['year_start']) ? $study['year_start'] : null,
                'year_end'         => isset($study['year_end']) ? $study['year_end'] : null,
                'authoring_entity' => isset($study['authoring_entity']) ? $study['authoring_entity'] : null,
            );
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Study filters on variables, in two steps (no join)
    // -------------------------------------------------------------------------
    //
    // Tags and custom facets are on the study documents only. A variable search applies them in two steps: the
    // published studies the filter matches (their survey_uid), then the variables of those studies
    // ({!terms f=var_survey_id}). A {!join} did this in one step, but joins cost a lot under high traffic.
    // The smaller side is sent: a filter matching more than half of the studies excludes the others instead
    // (-{!terms ...}). The ids are sorted, so the same filter is the same string and Solr's filterCache keeps it;
    // the id lists are cached in PHP for solr_study_filter_cache_seconds.

    /**
     * The variables of the published studies a study filter matches, as a filter on variable documents.
     *
     * @param string $study_fq a filter on study documents (tags:(...), fq_<name>:(...))
     * @return string|false a filter on variable documents; false when every published study matches
     */
    private function variables_of_studies($study_fq)
    {
        if ($study_fq === Catalog_filter_guard::NO_MATCH_SOLR) {
            return $study_fq;
        }
        $this->ci->load->driver('cache', array('adapter' => 'file'));
        $cache = $this->ci->cache->file->is_supported() ? $this->ci->cache->file : null;
        $key = 'solr_study_filter_' . substr(sha1(implode('|', array(
            $this->ci->config->item('solr_host'),
            $this->ci->config->item('solr_port'),
            $this->ci->config->item('solr_collection'),
            $study_fq,
        ))), 0, 24);
        if ($cache !== null) {
            $cached = $cache->get($key);
            if ($cached !== false) {
                return $cached;
            }
        }

        $matched = $this->count_studies($study_fq);
        $total = $this->count_studies(null);
        if ($matched === 0) {
            $filter = Catalog_filter_guard::NO_MATCH_SOLR;
        } elseif ($matched * 2 <= $total) {
            $filter = '{!terms f=var_survey_id}' . implode(',', $this->study_ids($study_fq, $matched));
        } elseif ($matched >= $total) {
            $filter = false;
        } else {
            $filter = '-{!terms f=var_survey_id}' . implode(',', $this->study_ids('*:* -(' . $study_fq . ')', $total - $matched));
        }

        if ($cache !== null) {
            $ttl = (int) $this->ci->config->item('solr_study_filter_cache_seconds');
            $cache->save($key, $filter, $ttl > 0 ? $ttl : 300);
        }
        return $filter;
    }

    /** Published studies a filter matches (null: all of them). */
    private function count_studies($study_fq)
    {
        $query = $this->solr_client->createSelect();
        $query->setQuery('doctype:1');
        $query->createFilterQuery('published')->setQuery('published:1');
        if ($study_fq !== null) {
            $query->createFilterQuery('study_filter')->setQuery($study_fq);
        }
        $query->setStart(0)->setRows(0);
        return (int) $this->solr_client->select($query)->getNumFound();
    }

    /**
     * The survey_uid of the published studies a filter matches, sorted.
     *
     * @param int $rows how many match (count_studies()): all are read in one request (studies are few)
     * @return int[]
     */
    private function study_ids($study_fq, $rows)
    {
        $query = $this->solr_client->createSelect();
        $query->setQuery('doctype:1');
        $query->createFilterQuery('published')->setQuery('published:1');
        $query->createFilterQuery('study_filter')->setQuery($study_fq);
        $query->setFields(array('survey_uid'));
        $query->setStart(0)->setRows(max(1, (int) $rows) + 100); // room for a study published since the count
        $ids = array();
        foreach ($this->solr_client->select($query)->getData()['response']['docs'] as $doc) {
            $ids[] = (int) (is_array($doc['survey_uid']) ? reset($doc['survey_uid']) : $doc['survey_uid']);
        }
        sort($ids, SORT_NUMERIC);
        return array_values(array_unique($ids));
    }

    private function solr_v_quick_search($surveyid = null, $limit = 50, $offset = 0)
    {
        $surveyid = (int)$surveyid;
        if ($surveyid <= 0) {
            return array('found' => 0, 'total' => 0, 'limit' => $limit, 'offset' => $offset, 'rows' => array());
        }

        $query   = $this->solr_client->createSelect();
        $helper  = $query->getHelper();
        $edismax = $query->getEDisMax();

        $query->setFields(array(
            'var_uid', 'vid', 'fid',
            'var_label', 'var_name', 'var_question',
        ));

        $query->createFilterQuery('doctype')->setQuery('doctype:2');
        $query->createFilterQuery('survey')->setQuery('var_survey_id:' . $surveyid);

        if ($this->variable_keywords) {
            $query->setQuery($this->escape_keywords($this->variable_keywords, $helper, 'variable'));
        }

        $edismax->setQueryFields($this->solr_variable_options['qf']);
        $edismax->setMinimumMatch($this->solr_variable_options['mm']);
        $edismax->setUserFields(implode(' ', array_unique(array_values($this->allowed_variable_search_fields))));

        $this->apply_variable_sorting($query, $this->variable_keywords);

        $page      = $this->begin_page($query, $limit, $offset);
        $resultset = $this->select($query, $page);
        $docs      = $this->map_variable_fields($resultset->getData()['response']['docs']);

        $this->ci->db->where('sid', $surveyid);
        $total = $this->ci->db->count_all_results('variables');

        $result = array(
            'found'  => $resultset->getNumFound(),
            'total'  => $total,
            'limit'  => $limit,
            'offset' => $page['offset'],
            'rows'   => $docs,
        );
        $result += $this->paging_fields($query, $resultset, $page, $limit);

        if ($this->debug) {
            $req = $this->solr_client->createRequest($query);
            $result['debug'] = array(
                'request_uri'       => urldecode($req->getUri()),
                'variable_keywords' => $this->variable_keywords,
                'survey_id'         => $surveyid,
            );
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Paging: numbered pages for the first solr_max_offset results, then cursors
    // -------------------------------------------------------------------------
    //
    // Solr sorts and holds start+rows results for every page, so a page number past solr_max_offset is refused
    // (Search_page_out_of_range_exception -> page_out_of_range) and the search continues with Solr's cursorMark, which
    // costs the same at any depth. The result carries the same paging fields as nada-ai's (max_offset, next_cursor,
    // prev_cursor, paging, found_is_lower_bound), which the catalog pager and the API already read.
    //
    // A cursor is NADA's token around Solr's mark: base64url JSON {v, f, m, o, h, b}
    //   f  fingerprint of the search (query, filters, sort, page size): a cursor of another search is cursor_invalid
    //   m  Solr cursorMark of the page; o its offset (for the page number)
    //   h  marks of up to solr_cursor_history previous cursor pages ("previous" past them goes back to b)
    //   b  [mark, offset] of the first page reached by cursor
    // Tokens are not signed: an edited one can only start a page elsewhere in the same search, and Solr rejects a mark
    // that does not fit the sort (cursor_invalid).

    /** Most study ids the sid filter takes. */
    const SID_MAX_IDS = 5000;

    /** Most characters a cursor token may have. */
    const CURSOR_MAX_LENGTH = 8192;

    private function max_offset()
    {
        return max(0, (int) $this->ci->config->item('solr_max_offset'));
    }

    /**
     * Set the query's window: the cursor's page, or the numbered page at $offset.
     *
     * @return array{offset: int, cursor: array|null, fingerprint: string}
     * @throws Search_cursor_exception a cursor that is unreadable or of another search
     * @throws Search_page_out_of_range_exception a page number past solr_max_offset
     */
    private function begin_page($query, $limit, $offset)
    {
        $limit       = max(1, (int) $limit);
        $offset      = max(0, (int) $offset);
        $fingerprint = $this->fingerprint($query, $limit);
        $cursor      = trim((string) $this->cursor);
        $max         = $this->max_offset();

        if ($cursor !== '' && $max > 0) {
            $state = $this->decode_cursor($cursor, $fingerprint);
            $query->setStart(0)->setRows($limit)->setCursorMark($state['m']);
            return array('offset' => $state['o'], 'cursor' => $state, 'fingerprint' => $fingerprint);
        }

        if ($max > 0 && $offset + $limit > $max) {
            throw new Search_page_out_of_range_exception($max);
        }

        $query->setStart($offset)->setRows($limit);
        return array('offset' => $offset, 'cursor' => null, 'fingerprint' => $fingerprint);
    }

    /**
     * Run a select. A cursor Solr cannot read becomes cursor_invalid. When the facet counts fail (the facet fields are
     * not in the schema yet), the search runs again without them and the sidebar keeps the database facets.
     */
    private function select($query, array $page, $with_facets = false)
    {
        try {
            return $this->solr_client->select($query);
        } catch (Solarium\Exception\HttpException $e) {
            if ($e->getCode() !== 400) {
                throw $e;
            }
            if ($page['cursor'] !== null && stripos($e->getMessage(), 'cursorMark') !== false) {
                throw new Search_cursor_exception('The cursor does not belong to this search; start again from the first page.');
            }
            if (!$with_facets) {
                throw $e;
            }
            log_message('error', 'Solr facet counts failed, the sidebar uses the database facets: ' . $e->getMessage());
            $this->facets_unavailable(true);
            $query->removeParam('json.facet');
            return $this->solr_client->select($query);
        }
    }

    /**
     * The paging fields of a result.
     *
     * @return array{max_offset: int|null, next_cursor: string|null, prev_cursor: string|null, paging: string, found_is_lower_bound: bool}
     */
    private function paging_fields($query, $resultset, array $page, $limit)
    {
        $max    = $this->max_offset();
        $out    = array(
            'max_offset'           => $max > 0 ? $max : null,
            'next_cursor'          => null,
            'prev_cursor'          => null,
            'paging'               => $page['cursor'] !== null ? 'cursor' : 'offset',
            'found_is_lower_bound' => false,
        );
        if ($max <= 0) {
            return $out;
        }

        $limit  = max(1, (int) $limit);
        $offset = $page['offset'];
        $found  = (int) $resultset->getNumFound();
        $fp     = $page['fingerprint'];
        $more   = $offset + $limit < $found;

        if ($page['cursor'] !== null) {
            $state = $page['cursor'];
            $mark  = $resultset->getNextCursorMark();
            if ($more && $mark !== null && $mark !== $state['m']) {
                $history = $state['h'];
                $history[] = $state['m'];
                $out['next_cursor'] = $this->encode_cursor($fp, $mark, $offset + $limit, $history, $state['b']);
            }
            if (!empty($state['h'])) {
                $history = $state['h'];
                $prev = array_pop($history);
                $out['prev_cursor'] = $this->encode_cursor($fp, $prev, max(0, $offset - $limit), $history, $state['b']);
            } elseif ($state['b'][1] < $offset) {
                // the history is used up: back to the first page reached by cursor (its page number shows where)
                $out['prev_cursor'] = $this->encode_cursor($fp, $state['b'][0], $state['b'][1], array(), $state['b']);
            }
            return $out;
        }

        // the last numbered page: the next one is reached by cursor
        if ($more && $offset + 2 * $limit > $max) {
            $mark = $this->mark_after($query, $offset + $limit);
            if ($mark !== null) {
                $out['next_cursor'] = $this->encode_cursor($fp, $mark, $offset + $limit, array(), array($mark, $offset + $limit));
            }
        }
        return $out;
    }

    /**
     * Solr's cursorMark after the first $rows results of $query: reads their ids only, at most solr_max_offset of
     * them, once per search (on its last numbered page).
     */
    private function mark_after($query, $rows)
    {
        $walk = clone $query;
        $walk->removeComponent('facetset');
        $walk->removeComponent('debug');
        $walk->removeParam('json.facet');
        $walk->setFields(array('id'))->setStart(0)->setRows($rows)->setCursorMark('*');
        try {
            return $this->solr_client->select($walk)->getNextCursorMark();
        } catch (Exception $e) {
            log_message('error', 'Solr: could not read the cursor for the next page — ' . $e->getMessage());
            return null;
        }
    }

    /** What a cursor must belong to: the query, filters, sort and page size (not the facets or the window). */
    private function fingerprint($query, $limit)
    {
        $filters = array();
        foreach ($query->getFilterQueries() as $key => $fq) {
            $filters[$key] = $fq->getQuery();
        }
        ksort($filters);
        return substr(sha1(json_encode(array(
            (string) $query->getQuery(),
            $filters,
            $query->getSorts(),
            (int) $limit,
        ))), 0, 16);
    }

    private function encode_cursor($fingerprint, $mark, $offset, array $history, array $boundary)
    {
        $keep = max(0, (int) $this->ci->config->item('solr_cursor_history'));
        $history = $keep > 0 ? array_slice(array_values($history), -$keep) : array();
        $json = json_encode(array(
            'v' => 1,
            'f' => $fingerprint,
            'm' => (string) $mark,
            'o' => (int) $offset,
            'h' => $history,
            'b' => array((string) $boundary[0], (int) $boundary[1]),
        ));
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * @return array{m: string, o: int, h: string[], b: array}
     * @throws Search_cursor_exception
     */
    private function decode_cursor($cursor, $fingerprint)
    {
        $invalid = function () {
            return new Search_cursor_exception('The cursor does not belong to this search; start again from the first page.');
        };
        if (strlen($cursor) > self::CURSOR_MAX_LENGTH || !preg_match('/^[A-Za-z0-9_-]+$/', $cursor)) {
            throw $invalid();
        }
        $state = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true, 4);
        $is_mark = function ($m) {
            return is_string($m) && $m !== '' && strlen($m) <= 2048 && preg_match('/^[A-Za-z0-9+\/=]+$/', $m);
        };
        if (!is_array($state)
            || ($state['v'] ?? null) !== 1
            || ($state['f'] ?? null) !== $fingerprint
            || !$is_mark($state['m'] ?? null)
            || !is_int($state['o'] ?? null) || $state['o'] < 0
            || !is_array($state['h'] ?? null)
            || count($state['h']) > max(0, (int) $this->ci->config->item('solr_cursor_history'))
            || !is_array($state['b'] ?? null) || count($state['b']) !== 2
            || !$is_mark($state['b'][0]) || !is_int($state['b'][1])
        ) {
            throw $invalid();
        }
        foreach ($state['h'] as $mark) {
            if (!$is_mark($mark)) {
                throw $invalid();
            }
        }
        return array('m' => $state['m'], 'o' => $state['o'], 'h' => array_values($state['h']), 'b' => $state['b']);
    }

    // -------------------------------------------------------------------------
    // Dynamic sidebar facets (facet_mode dynamic), in nada-ai's facet_counts shape
    // -------------------------------------------------------------------------
    //
    // One JSON facet request with the page (no second search). Each facet ignores its own filter (excludeTags), so a
    // value can be added to a selection; every other filter narrows it. Counts are studies: one document per study.
    // Catalog_facet_labels adds the labels and Catalog_browse_service builds the sidebar from them, as for nada-ai.

    /** nada-ai facet key => [Solr field, filter tag] */
    private $facet_fields = array(
        'countries'      => array('countries', 'f_countries'),
        'regions'        => array('regions', 'f_regions'),
        'collections'    => array('repo_ids', 'f_collections'),
        'form_ids'       => array('formid', 'f_form_ids'),
        'data_class_ids' => array('data_class_id', 'f_data_class_ids'),
        'tags'           => array('tags_str', 'f_tags'),
        'databases'      => array('ts_databases', 'f_databases'),
    );

    const FACETS_UNAVAILABLE_KEY = 'solr_dynamic_facets_unavailable';
    const FACETS_UNAVAILABLE_TTL = 600;

    /** The json.facet request for the facets asked for ($facet_request), or null: none, or turned off. */
    private function facet_json()
    {
        if (!$this->ci->config->item('solr_dynamic_facets') || $this->facets_unavailable()) {
            return null;
        }
        $request = is_array($this->facet_request) ? $this->facet_request : array();
        $keys = array_values(array_unique(array_map('strval', (array) ($request['keys'] ?? array()))));
        $user = array_values(array_unique(array_map('strval', (array) ($request['user'] ?? array()))));
        if (empty($keys) && empty($user)) {
            return null;
        }

        $size = max(1, min(5000, (int) ($this->ci->config->item('solr_facet_size') ?: 500)));
        $json = array();
        foreach ($keys as $key) {
            if ($key === 'years') {
                $json['years'] = array(
                    'type'   => 'query',
                    'q'      => '*:*',
                    'domain' => array('excludeTags' => 'f_years'),
                    'facet'  => array('min' => 'min(years)', 'max' => 'max(years)'),
                );
            } elseif (isset($this->facet_fields[$key])) {
                list($field, $tag) = $this->facet_fields[$key];
                $json['v_' . $key] = $this->terms_facet($field, $tag, $size);
            }
        }
        // user facets by the names this catalog knows (never a field name from the request)
        $known = array();
        foreach ($this->user_facets as $fc) {
            $known[$fc['name']] = true;
        }
        foreach ($user as $name) {
            if (isset($known[$name]) && preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                $json['u_' . $name] = $this->terms_facet('fq_' . $name, 'f_u_' . $name, $size);
            }
        }
        return empty($json) ? null : $json;
    }

    private function terms_facet($field, $tag, $size)
    {
        return array(
            'type'       => 'terms',
            'field'      => $field,
            'limit'      => $size,
            'mincount'   => 1,
            'numBuckets' => true,
            'domain'     => array('excludeTags' => $tag),
        );
    }

    /**
     * Solr's json facets as nada-ai's facet_counts: {values: {key: {buckets, more}}, user: {name: {...}}, years}.
     * A facet Solr leaves out (no study matched) has no buckets.
     */
    private function facet_counts(array $facets, array $requested)
    {
        $out = array('values' => array(), 'user' => array(), 'years' => null);
        foreach ($requested as $name => $definition) {
            if ($name === 'years') {
                $years = $facets['years'] ?? array();
                $has = isset($years['min'], $years['max']) && (int) ($years['count'] ?? 0) > 0;
                $out['years'] = array(
                    'min' => $has ? (int) $years['min'] : null,
                    'max' => $has ? (int) $years['max'] : null,
                );
                continue;
            }
            $raw = $facets[$name] ?? array();
            $buckets = array();
            foreach ((array) ($raw['buckets'] ?? array()) as $bucket) {
                $buckets[] = array('value' => (string) $bucket['val'], 'count' => (int) $bucket['count']);
            }
            $counted = array(
                'buckets' => $buckets,
                'more'    => isset($raw['numBuckets']) && (int) $raw['numBuckets'] > count($buckets),
            );
            if (strpos($name, 'u_') === 0) {
                $out['user'][substr($name, 2)] = $counted;
            } else {
                $out['values'][substr($name, 2)] = $counted;
            }
        }
        return $out;
    }

    /**
     * Whether the facet counts failed lately (the facet fields are not in the schema yet). Remembered for
     * FACETS_UNAVAILABLE_TTL seconds so each search does not fail and run again.
     */
    private function facets_unavailable($set = null)
    {
        $this->ci->load->driver('cache', array('adapter' => 'file'));
        $cache = $this->ci->cache->file->is_supported() ? $this->ci->cache->file : null;
        // per Solr core: another core (another site, a rebuilt index) has its own answer
        $key = self::FACETS_UNAVAILABLE_KEY . '_' . substr(md5(implode('|', array(
            $this->ci->config->item('solr_host'),
            $this->ci->config->item('solr_port'),
            $this->ci->config->item('solr_collection'),
        ))), 0, 12);
        if ($set === true) {
            if ($cache !== null) {
                $cache->save($key, 1, self::FACETS_UNAVAILABLE_TTL);
            }
            return true;
        }
        return $cache !== null && $cache->get($key) !== false;
    }

    // -------------------------------------------------------------------------
    // Filter builders — each returns a Solr filter string or false
    // -------------------------------------------------------------------------

    private function _build_topics_query()
    {
        $supplied = array_filter((array)$this->topics, 'strlen');
        $ids = array_filter(array_map('intval', $supplied));
        if (empty($ids)) {
            return empty($supplied) ? false : Catalog_filter_guard::NO_MATCH_SOLR;
        }
        // `topics` (survey_topics.tid); the field was named topics_id here, which the index never had
        return 'topics:(' . implode(' OR ', $ids) . ')';
    }

    /** Timeseries databases (timeseries_db_links.db_idno): series that belong to any of them. */
    private function _build_database_query()
    {
        $supplied = array_filter(array_map('trim', array_map('strval', (array)$this->database)), 'strlen');
        if (empty($supplied)) return false;

        $helper = $this->solr_client->createSelect()->getHelper();
        $terms = array();
        foreach ($supplied as $idno) {
            $terms[] = $helper->escapePhrase($idno);
        }
        return 'ts_databases:(' . implode(' OR ', $terms) . ')';
    }

    /**
     * Variables of unpublished studies, to leave out: their documents carry no published flag. Unpublished studies
     * are usually few, so they are excluded by id (a terms query, no join); false when there are none.
     */
    private function _build_unpublished_variables_query()
    {
        $this->ci->db->select('id');
        // NULL is unpublished too (`published != 1` alone leaves NULL rows out)
        $this->ci->db->where('(published IS NULL OR published <> 1)', null, false);
        $ids = array_map('intval', array_column($this->ci->db->get('surveys')->result_array(), 'id'));
        if (empty($ids)) {
            return false;
        }
        sort($ids);
        return '-{!terms f=var_survey_id}' . implode(',', $ids);
    }

    private function _build_countries_query()
    {
        //accepts country IDs, names, ISO2/ISO3 codes and aliases, in any mix.
        //unresolvable values fail closed (no results) rather than dropping the filter.
        $ids = Catalog_country_resolver::resolve($this->countries);
        if (empty($ids)) return false;

        //the resolver's -1 sentinel cannot be emitted as a term here: Lucene reads a leading
        //"-" as the NOT operator, so countries:(-1) would return everything except country 1.
        if (Catalog_country_resolver::is_no_match($ids)) {
            return Catalog_filter_guard::NO_MATCH_SOLR;
        }

        return 'countries:(' . implode(' OR ', array_map('intval', $ids)) . ')';
    }

    /**
     * ISO3 country codes. Mirrors the DB drivers: only 3-character codes are considered,
     * and codes that resolve to nothing fail closed.
     */
    private function _build_countries_iso3_query()
    {
        $raw = trim((string)$this->country_iso3);
        if ($raw === '') return false;

        $codes = array();
        foreach (explode(',', $raw) as $code) {
            $code = trim($code);
            if (strlen($code) === 3) {
                $codes[] = $code;
            }
        }

        if (empty($codes)) return Catalog_filter_guard::NO_MATCH_SOLR;

        $ids = Catalog_country_resolver::resolve($codes);
        if (empty($ids) || Catalog_country_resolver::is_no_match($ids)) {
            return Catalog_filter_guard::NO_MATCH_SOLR;
        }

        return 'countries:(' . implode(' OR ', array_map('intval', $ids)) . ')';
    }

    /**
     * Restrict to an explicit list of survey ids.
     */
    private function _build_sid_query()
    {
        $raw = trim((string)$this->sid);
        if ($raw === '') return false;

        $ids = array();
        foreach (explode(',', $raw) as $item) {
            $item = trim($item);
            if (is_numeric($item) && (int)$item > 0) {
                $ids[] = (int)$item;
            }
        }

        if (empty($ids)) return Catalog_filter_guard::NO_MATCH_SOLR;

        // a terms query, not an OR list: no maxBooleanClauses limit (1024) on long lists. At most SID_MAX_IDS ids, as
        // nada-ai's API_MAX_SIDS.
        $ids = array_slice(array_values(array_unique($ids)), 0, self::SID_MAX_IDS);
        return '{!terms f=survey_uid}' . implode(',', $ids);
    }

    private function _build_regions_query()
    {
        $supplied = array_filter((array)$this->regions, 'strlen');
        $ids = array_filter(array_map('intval', $supplied));
        if (empty($ids)) {
            //nothing supplied -> no filter; supplied but all invalid -> fail closed
            return empty($supplied) ? false : Catalog_filter_guard::NO_MATCH_SOLR;
        }
        return 'regions:(' . implode(' OR ', $ids) . ')';
    }

    private function _build_years_query()
    {
        $from = (int)$this->from;
        $to   = (int)$this->to;
        if ($from > 0 && $to > 0 && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        if ($from === 0 && $to === 0) return false;
        $f = $from > 0 ? $from : '*';
        $t = $to   > 0 ? $to   : '*';
        return array(sprintf('years:[%s TO %s]', $f, $t));
    }

    private function _build_dataset_type_query()
    {
        $types = array_filter(array_map('trim', (array)$this->type), 'strlen');
        if (empty($types)) return false;
        // Strip all chars that are not safe in a Solr term
        $safe = array_filter(array_map(function($t) {
            return preg_replace('/[^a-zA-Z0-9_\-]/', '', $t);
        }, $types), 'strlen');
        if (empty($safe)) return Catalog_filter_guard::NO_MATCH_SOLR;
        return 'dataset_type:(' . implode(' OR ', $safe) . ')';
    }

    private function _build_collections_query()
    {
        $repos = array_filter(array_map('trim', (array)$this->collections), 'strlen');
        if (empty($repos)) return false;
        $safe = array_filter(array_map(function($r) {
            return preg_replace('/[^a-zA-Z0-9_\-]/', '', $r);
        }, $repos), 'strlen');
        if (empty($safe)) return Catalog_filter_guard::NO_MATCH_SOLR;
        return 'repositories:(' . implode(' OR ', $safe) . ')';
    }

    private function _build_dtype_query()
    {
        $supplied = array_filter((array)$this->dtype, 'strlen');
        $ids = array_filter(array_map('intval', $supplied));
        if (empty($ids)) {
            //nothing supplied -> no filter; supplied but all invalid -> fail closed
            return empty($supplied) ? false : Catalog_filter_guard::NO_MATCH_SOLR;
        }
        return 'formid:(' . implode(' OR ', $ids) . ')';
    }

    private function _build_data_class_query()
    {
        $supplied = array_filter((array)$this->data_class, 'strlen');
        $ids = array_filter(array_map('intval', $supplied));
        if (empty($ids)) {
            return empty($supplied) ? false : Catalog_filter_guard::NO_MATCH_SOLR;
        }
        return 'data_class_id:(' . implode(' OR ', $ids) . ')';
    }

    private function _build_tags_query()
    {
        $supplied = array_filter(array_map('trim', (array)$this->tags), 'strlen');
        if (empty($supplied)) return false;

        $helper = $this->solr_client->createSelect()->getHelper();

        $terms = array();
        foreach ($supplied as $tag) {
            $terms[] = $helper->escapePhrase($tag);
        }

        if (empty($terms)) return Catalog_filter_guard::NO_MATCH_SOLR;

        return 'tags:(' . implode(' OR ', $terms) . ')';
    }

    private function _build_varcount_query()
    {
        if ($this->varcount === '>0' || $this->varcount === 'with_vars' || $this->varcount === '1') {
            return 'varcount:[1 TO *]';
        }
        if ($this->varcount === '0') {
            return 'varcount:0';
        }
        return false;
    }

    private function _build_created_query()
    {
        $parts = explode('-', $this->created);
        $start = strtotime($parts[0] ?? '');
        if (!$start) return false;
        $end = (isset($parts[1]) && strtotime($parts[1]))
            ? strtotime($parts[1]) + 86399
            : $start + 86399;
        return sprintf('created:[%d TO %d]', $start, $end);
    }

    protected function _build_facet_query($facet_name, $values)
    {
        // a comma-separated string (the search API passes the parameter as given) or an array
        $values = is_array($values) ? $values : explode(',', (string) $values);
        $supplied = array_filter(array_map('trim', $values), 'strlen');
        $values = array_filter(array_map('intval', $supplied));
        if (empty($values)) {
            return empty($supplied) ? false : Catalog_filter_guard::NO_MATCH_SOLR;
        }
        return $facet_name . ':(' . implode(' OR ', $values) . ')';
    }

    /**
     * Give Solr result rows the same shape the DB drivers return.
     *
     * Solr omits any field that is absent or empty on a document, so rows come back with keys
     * missing — while a SQL SELECT always returns every column (NULL when empty). Consumers
     * such as the CSV export and the card views index these keys directly, so a missing key
     * raises "Undefined array key". Fill any field that was requested but not returned.
     *
     * @param array $docs   Raw Solr documents
     * @param array $fields The setFields() list, entries optionally "alias:solr_field"
     * @return array
     */
    private function normalize_docs(array $docs, array $fields)
    {
        $keys = array();
        foreach ($fields as $field) {
            $pos    = strpos($field, ':');
            $keys[] = ($pos !== false) ? substr($field, 0, $pos) : $field;
        }

        $template = array_fill_keys($keys, null);

        foreach ($docs as $idx => $doc) {
            $docs[$idx] = array_merge($template, (array)$doc);
        }

        return $docs;
    }

    // -------------------------------------------------------------------------
    // Helper: apply a filter query only when value is non-false
    // -------------------------------------------------------------------------

    private function apply_filter($query, $key, $value, $tag = null)
    {
        if ($value === false || $value === '' || $value === null) return;
        $fq = $query->createFilterQuery($key)->setQuery($value);
        if ($tag) {
            $fq->addTag($tag);
        }
    }

    // -------------------------------------------------------------------------
    // Sorting
    // -------------------------------------------------------------------------

    private function apply_sorting($query, $fulltext_keywords)
    {
        $def_by  = $this->ci->config->item('catalog_default_sort_by');
        $def_ord = $this->ci->config->item('catalog_default_sort_order');
        list($sort_by, $sort_order) = Catalog_study_sort::resolve(
            $fulltext_keywords,
            $this->sort_by,
            $this->sort_order,
            $def_by,
            $def_ord
        );

        $asc  = $query::SORT_ASC;
        $desc = $query::SORT_DESC;
        $dir  = ($sort_order === 'asc') ? $asc : $desc;

        $query->addSort($this->sort_allowed_fields[$sort_by], $dir);

        switch ($sort_by) {
            case 'country':
            case 'nation':
                $query->addSort($this->sort_allowed_fields['year'],  $desc);
                $query->addSort($this->sort_allowed_fields['title'], $asc);
                break;
            case 'title':
                $query->addSort($this->sort_allowed_fields['year'],  $desc);
                break;
            case 'year':
                $query->addSort($this->sort_allowed_fields['nation'], $asc);
                $query->addSort($this->sort_allowed_fields['title'],  $asc);
                break;
            case 'rank':
            case 'relevance':
                $query->addSort($this->sort_allowed_fields['year'],  $desc);
                $query->addSort($this->sort_allowed_fields['title'], $asc);
                break;
        }

        // the unique key last: a stable order for equal values, which Solr's cursorMark requires
        $query->addSort('id', $asc);
    }

    // -------------------------------------------------------------------------
    // Result formatting
    // -------------------------------------------------------------------------

    private function map_variable_fields(array $docs): array
    {
        return array_map(function($doc) {
            $out = array();
            foreach ($doc as $field => $value) {
                $out[$this->variable_field_map[$field] ?? $field] = $value;
            }
            return $out;
        }, $docs);
    }

    private function fetch_citation_counts(array $docs): array
    {
        $ids = array_filter(array_map('intval', array_column($docs, 'id')));
        if (empty($ids)) return array();
        $this->ci->db->select('sid, count(sid) as total');
        $this->ci->db->where_in('sid', $ids);
        $this->ci->db->group_by('sid');
        $rows = $this->ci->db->get('survey_citations')->result_array();
        $result = array();
        foreach ($rows as $row) {
            $result[$row['sid']] = (int)$row['total'];
        }
        return $result;
    }

    // -------------------------------------------------------------------------
    // Solr utility
    // -------------------------------------------------------------------------

    function solr_total_count($doctype = 1)
    {
        $query = $this->solr_client->createSelect();
        $filters = $this->total_filters($doctype);
        $query->setQuery(array_shift($filters));
        foreach ($filters as $i => $filter) {
            $query->createFilterQuery('total' . $i)->setQuery($filter);
        }
        $query->setStart(0)->setRows(0);
        return $this->solr_client->select($query)->getNumFound();
    }

    /**
     * What 'total' counts: the published documents of a doctype in the active collection (variable documents have no
     * published field: those of unpublished studies are excluded by id).
     *
     * @return string[] queries, all to match
     */
    private function total_filters($doctype)
    {
        $filters = array('doctype:' . (int) $doctype);
        if ((int) $doctype === 2) {
            $unpublished = $this->_build_unpublished_variables_query();
            if ($unpublished) {
                $filters[] = $unpublished;
            }
        } else {
            $filters[] = 'published:1';
        }
        if (!empty($this->repo)) {
            $helper = $this->solr_client->createSelect()->getHelper();
            $filters[] = 'repositories:' . $helper->escapeTerm((string) $this->repo);
        }
        return $filters;
    }

    /** 'total' as a json facet of the main request: a query facet over its own domain, not the search's. */
    private function total_facet($doctype)
    {
        return array('type' => 'query', 'q' => '*:*', 'domain' => array('query' => $this->total_filters($doctype)));
    }

    /** 'total' from a response's facets; a separate request when it has none (the facets were refused and dropped). */
    private function total_from(array $data, $doctype)
    {
        if (isset($data['facets']['_total']['count'])) {
            return (int) $data['facets']['_total']['count'];
        }
        return $this->solr_total_count($doctype);
    }

    private function get_dataset_type_counts_from_solr()
    {
        try {
            $query = $this->solr_client->createSelect();
            $query->setQuery('doctype:1 AND published:1');
            $query->setRows(0);
            $query->getFacetSet()->createFacetField('dataset_types')->setField('dataset_type');
            $facet  = $this->solr_client->select($query)->getFacetSet()->getFacet('dataset_types');
            $counts = array();
            if ($facet) {
                foreach ($facet as $value => $count) {
                    $counts[$value] = $count;
                }
            }
            return $counts ?: array('survey' => $this->solr_total_count(1));
        } catch (Exception $e) {
            log_message('error', 'Solr: failed to get type counts — ' . $e->getMessage());
            return array('survey' => $this->solr_total_count(1));
        }
    }

    private function get_country_id_by_name(array $names)
    {
        $this->ci->db->select('countryid');
        $this->ci->db->where_in('name', $names);
        $rows = $this->ci->db->get('countries')->result_array();
        return array_column($rows, 'countryid');
    }

    // -------------------------------------------------------------------------
    // Input validation / sanitization
    // -------------------------------------------------------------------------

    private function validate_parameter($key, $value)
    {
        switch ($key) {
            case 'from':
            case 'to':
                return max(0, (int)$value);
            case 'study_keywords':
            case 'variable_keywords':
                return $this->sanitize_keywords((string)$value);
            case 'repo':
            case 'created':
                return trim(strip_tags((string)$value));
            case 'varcount':
                return in_array($value, array('0', '>0', 'with_vars', '1')) ? $value : '';
            case 'countries':
            case 'regions':
            case 'topics':
            case 'collections':
            case 'type':
            case 'dtype':
            case 'data_class':
            case 'tags':
            case 'database':
                // Browse tab_type is a string; type facet / filter_catalog_type_param is an array.
                if (is_string($value) && $value !== '') {
                    $value = array_map('trim', explode(',', $value));
                }
                if (!is_array($value)) {
                    return array();
                }
                // tags and database idnos are text: a numeric one stays a string
                $text = in_array($key, array('tags', 'database'), true);
                $value = array_values(array_filter(array_map(function ($item) use ($text) {
                    if (is_array($item) || is_object($item)) {
                        return '';
                    }
                    return (!$text && is_numeric($item)) ? (int) $item : trim(strip_tags((string) $item));
                }, $value), function ($item) {
                    return $item !== '' && $item !== null;
                }));
                // each value is one clause: cap them (solr_filter_max_values)
                $max = (int) $this->ci->config->item('solr_filter_max_values');
                return $max > 0 ? array_slice($value, 0, $max) : $value;
            case 'cursor':
                return is_string($value) ? trim($value) : '';
            case 'facet_request':
                return is_array($value) ? $value : array();
            case 'sort_by':
                // the variable view also sorts by name and label (apply_variable_sorting())
                return (array_key_exists($value, $this->sort_allowed_fields) || in_array($value, array('name', 'labl'), true)) ? $value : '';
            case 'sort_order':
                return in_array(strtolower($value), $this->sort_allowed_order) ? strtolower($value) : 'asc';
            case 'debug':
                return (bool)$value;
            default:
                return is_string($value) ? trim(strip_tags($value)) : $value;
        }
    }

    /**
     * Keywords as searched: tags and control characters removed, at most solr_keywords_max_length characters (cut on
     * a character, not a byte) and solr_keywords_max_terms terms. Each term becomes one clause per query field, so an
     * unbounded keyword string could pass Solr's maxBooleanClauses and fail, or cost far more than any real search.
     */
    private function sanitize_keywords($keywords)
    {
        $keywords = trim(strip_tags($keywords));
        $keywords = $this->sanitize_query($keywords);

        $max_length = (int) $this->ci->config->item('solr_keywords_max_length') ?: 300;
        if (mb_strlen($keywords, 'UTF-8') > $max_length) {
            $keywords = trim(mb_substr($keywords, 0, $max_length, 'UTF-8'));
        }

        $max_terms = (int) $this->ci->config->item('solr_keywords_max_terms') ?: 24;
        $terms = $this->tokenize_query($keywords, false);
        if (count($terms) > $max_terms) {
            $keywords = implode(' ', array_slice($terms, 0, $max_terms));
        }
        return $keywords;
    }

    private function sanitize_query($query)
    {
        if (empty($query)) return '';
        $query = preg_replace('/[\x{200B}\x{00AD}\p{C}]+/u', '', $query);
        $query = preg_replace('/\s+/u', ' ', $query);
        return trim($query);
    }

    // -------------------------------------------------------------------------
    // Keyword escaping / query building
    // -------------------------------------------------------------------------

    /** @param string $search_type survey | variable: which field:value names are allowed */
    private function escape_keywords($keywords, $helper, $search_type = 'survey')
    {
        if (empty($keywords)) return '';
        $keywords = $this->sanitize_query($keywords);
        if (empty($keywords)) return '';

        // field:value syntax — e.g. title:health nation:Kenya (variables: var_name:age survey_title:census)
        if (preg_match('/[a-zA-Z_]+:/', $keywords)) {
            $parsed = $this->parse_field_specific_query($keywords, $search_type);
            return $this->build_field_specific_solr_query($parsed, $helper);
        }

        // "exact phrase"
        if (preg_match('/^".*"$/', $keywords)) {
            return preg_replace('/([+&\-|(){}[\]^~*?:\/\\\\])/', '\\\\$1', $keywords);
        }

        // +must -exclude
        if (preg_match('/[+\-]/', $keywords)) {
            return $this->process_advanced_query($keywords);
        }

        // plain keywords
        return preg_replace('/([+\-&|(){}[\]^"~*?:\/\\\\])/', '\\\\$1', $keywords);
    }

    private function process_advanced_query($query)
    {
        return implode(' ', array_map(
            array($this, 'process_query_token'),
            $this->tokenize_query($query, true)
        ));
    }

    /**
     * Tokenize on whitespace while respecting quoted phrases.
     * When $allow_single_quotes is true, single quotes are also phrase delimiters.
     */
    private function tokenize_query($query, $allow_single_quotes = false)
    {
        $tokens     = array();
        $current    = '';
        $in_quotes  = false;
        $quote_char = '';

        for ($i = 0; $i < strlen($query); $i++) {
            $c        = $query[$i];
            $is_quote = ($c === '"' || ($allow_single_quotes && $c === "'"));

            if ($is_quote && !$in_quotes) {
                $in_quotes  = true;
                $quote_char = $c;
                $current   .= $c;
            } elseif ($c === $quote_char && $in_quotes) {
                $in_quotes  = false;
                $quote_char = '';
                $current   .= $c;
            } elseif ($c === ' ' && !$in_quotes) {
                if ($current !== '') $tokens[] = $current;
                $current = '';
            } else {
                $current .= $c;
            }
        }

        // Unclosed quote — strip the opening quote character
        if ($in_quotes && $current !== '') {
            $current = substr($current, 1);
        }
        if ($current !== '') $tokens[] = $current;

        return $tokens;
    }

    private function process_query_token($token)
    {
        // +term or -term
        if (preg_match('/^([+\-])(.+)$/', $token, $m)) {
            $term    = trim($m[2], '"\'');
            $escaped = preg_replace('/([+&\-|(){}[\]^~*?:\/\\\\])/', '\\\\$1', $term);
            return $m[1] . $escaped;
        }

        // "quoted phrase"
        if (preg_match('/^["\'].*["\']$/', $token)) {
            return preg_replace('/([+&\-|(){}[\]^~*?:\/\\\\])/', '\\\\$1', $token);
        }

        // plain term
        return preg_replace('/([+\-&|(){}[\]^"~*?:\/\\\\])/', '\\\\$1', $token);
    }

    private function parse_field_specific_query($keywords, $search_type = 'survey')
    {
        $allowed = ($search_type === 'variable')
            ? $this->allowed_variable_search_fields
            : $this->allowed_search_fields;

        $parsed = array('field_queries' => array(), 'general_terms' => array());

        foreach ($this->tokenize_query($keywords) as $token) {
            if (preg_match('/^([a-zA-Z_]+):(.+)$/', $token, $m)) {
                $field = strtolower($m[1]);
                $value = trim($m[2], '"\'');
                if (isset($allowed[$field])) {
                    $parsed['field_queries'][$allowed[$field]][] = $value;
                } else {
                    $parsed['general_terms'][] = $token;
                }
            } else {
                $parsed['general_terms'][] = $token;
            }
        }

        return $parsed;
    }

    private function build_field_specific_solr_query($parsed, $helper)
    {
        $parts = array();

        foreach ($parsed['field_queries'] as $field => $values) {
            foreach ($values as $v) {
                $parts[] = $field . ':' . $helper->escapeTerm($v);
            }
        }

        if (!empty($parsed['general_terms'])) {
            $general = implode(' ', $parsed['general_terms']);
            $trimmed = trim($general);

            if (preg_match('/^".*"$/', $trimmed)) {
                $parts[] = preg_replace('/([+&\-|(){}[\]^~*?:\/\\\\])/', '\\\\$1', $trimmed);
            } elseif (preg_match('/[+\-]/', $trimmed)) {
                $parts[] = $this->process_advanced_query($trimmed);
            } else {
                $parts[] = preg_replace('/([+\-&|(){}[\]^"~*?:\/\\\\])/', '\\\\$1', $general);
            }
        }

        return implode(' AND ', $parts);
    }

    // -------------------------------------------------------------------------
    // Variable match helpers
    // -------------------------------------------------------------------------

    /**
     * Query doctype:2 variable documents with $keywords, restricted to the
     * survey IDs on the current page, and facet by var_survey_id.
     * Returns [ survey_id => match_count ] — the real "N variables found" number.
     *
     * @param  int[]  $id_list   Survey UIDs on the current result page
     * @param  string $keywords  Raw search string (same as passed to the study query)
     * @return array             [ survey_id => int ]
     */
    private function search_variable_counts(array $id_list, $keywords)
    {
        if (empty($id_list) || trim($keywords) === '') {
            return array();
        }

        $query  = $this->solr_client->createSelect();
        $helper = $query->getHelper();

        // Match variables only
        $query->createFilterQuery('doctype')->setQuery('doctype:2');

        // Restrict to studies on this page
        $sid_filter = 'var_survey_id:(' . implode(' OR ', array_map('intval', $id_list)) . ')';
        $query->createFilterQuery('sids')->setQuery($sid_filter);

        // Apply the same keyword query via edismax on variable fields
        $edismax = $query->getEDisMax();
        $edismax->setQueryFields($this->solr_variable_options['qf']);
        $edismax->setMinimumMatch($this->solr_variable_options['mm']);
        $query->setQuery($this->escape_keywords($keywords, $helper));

        // We only need facet counts, not documents
        $query->setRows(0);

        // Facet on var_survey_id to get per-study counts
        $facet = $query->getFacetSet()->createFacetField('by_survey');
        $facet->setField('var_survey_id');
        $facet->setLimit(count($id_list));
        $facet->setMinCount(1);

        try {
            $resultset = $this->solr_client->select($query);
        } catch (Exception $e) {
            log_message('error', 'Catalog_search_solr::search_variable_counts — ' . $e->getMessage());
            return array();
        }

        $counts = array();
        $facet_result = $resultset->getFacetSet()->getFacet('by_survey');
        if ($facet_result) {
            foreach ($facet_result as $sid => $count) {
                $counts[(int)$sid] = (int)$count;
            }
        }
        return $counts;
    }
}
