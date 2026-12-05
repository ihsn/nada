<?php  if ( ! defined('BASEPATH')) exit('No direct script access allowed');
/**
 * Data Catalog Search Class for MYSQL FULLTEXT Database
 * 
 * 
 *
 * @category	Data Catalog Search
 * @link		-
 *
 */

if (! class_exists('Catalog_country_resolver', false)) {
	require_once dirname(__FILE__) . '/Catalog_country_resolver.php';
}

if (! class_exists('Catalog_filter_guard', false)) {
	require_once dirname(__FILE__) . '/Catalog_filter_guard.php';
}

if (! class_exists('Catalog_db_paging', false)) {
	require_once dirname(__FILE__) . '/Catalog_db_paging.php';
}

class Catalog_search_mysql{

	use Catalog_db_paging_driver;
	
	var $ci;
	
	//search fields	
	var $study_keywords='';
	var $variable_keywords='';
	var $variable_fields=array();
	var $topics=array();
	var $tags=array();
	var $countries=array();
	var $regions=array();
	var $from=0;
	var $to=0;
	var $repo='';
	var $type=array();
	var $data_class=array();
	var $collections=array();
	var $dtype=array();//data access type
	var $database=array();//timeseries database filter (db_idno values)
    var $sid=''; //comma separated list of survey IDs
	var $exclude_sid=array();//survey IDs left out of the rows and of found (not of the counts by type); see _build_exclude_sid_query()
	var $country_iso3=''; //comma seperated list country iso3 codes	
	var $created='';
	var $cursor='';//a next_cursor/prev_cursor of an earlier page of the same search (see Catalog_db_paging)
	var $search_fallback=false;//true when the search stands in for Solr (Catalog_search_solr::in_database()): no extras

	var $user_facets = array();
	var $search_result;
	var $search_found_rows;
	var $total_surveys;
	var $params;

	//allowed variable search fields
	var $variable_allowed_fields=array('labl','name','qstn','catgry');
	
	//allowed sort options
	var $sort_allowed_fields=array(
						'rank'=>'rank_',
						'relevance'=>'rank_',
						'title'=>'surveys.title',
						'country'=>'surveys.nation',
						'nation'=>'surveys.nation',
						'year'=>'surveys.year_start',
						'proddate'=>'surveys.year_start',
						'popularity'=>'surveys.total_views',
						'total_views'=>'surveys.total_views',
						'created'=>'surveys.created',
						'changed'=>'surveys.changed'
					);
	var	$sort_allowed_order=array('asc','desc');
	
	//default sort
	var $sort_by='title';
	var $sort_order='ASC';
	
		
    /**
	 * Constructor
	 *
	 * @access	public
	 * @param	array	initialization parameters
	 */
	function __construct($params = array())
	{
		$this->ci=& get_instance();
		$this->ci->load->config('noise_words');
		$this->ci->load->model("Facet_model");
		$this->user_facets=$this->ci->Facet_model->select_all('user', 1);
		
		//change default sort if regional search is ON
		if ($this->ci->config->item("regional_search")=='yes')
		{
			$this->sort_by='nation';
		}

		if (count($params) > 0)
		{
			$this->initialize($params);
		}
		
		log_message('debug', "Catalog_search Class Initialized");
		$this->params=$params;
	}
	
	function initialize($params=array())
	{
		if (count($params) > 0)
		{
			foreach ($params as $key => $val)
			{
				if ($key === 'ci')
				{
					continue;
				}
				if (property_exists($this, $key))
				{
					$this->$key = $val;
				}
			}
		}
	}

	//perform the search
	public function search($limit=15, $offset=0)
	{
		if (!class_exists('Catalog_study_idno_lookup', false)) {
			require_once dirname(__FILE__) . '/Catalog_study_idno_lookup.php';
		}
		$idno_result = Catalog_study_idno_lookup::try_search($this, $limit, $offset);
		if ($idno_result !== null) {
			return $idno_result;
		}

		//keyword clause is needed separately for the rank_ column; repository for the catalog total
		$study=$this->_build_study_query();
		$repository=$this->_build_repository_query();

		//single WHERE shared by the row query and the found-count so the two can never disagree
		$where=$this->_build_search_where_sql(true, true);

		$sort_order=in_array($this->sort_order,$this->sort_allowed_order) ? $this->sort_order : 'ASC';

		$sort_by='surveys.title';
		if (array_key_exists($this->sort_by,$this->sort_allowed_fields))
		{
			$sort_by=$this->sort_allowed_fields[$this->sort_by];
		}
		else
		{
			if ($this->ci->config->item("regional_search")=='yes')
			{
				$sort_by='surveys.nation';
			}
		}

		if(empty($study) && $sort_by=='rank_'){
			$sort_by='surveys.title';
		}

		$paging=$this->study_paging($sort_by, $sort_order, $limit);
		$paging->begin($this->cursor, $offset);

		//study fields returned by the select statement
		$study_fields='surveys.id as id, surveys.type, surveys.idno as idno, surveys.doi, surveys.title,surveys.subtitle,surveys.nation,surveys.authoring_entity';
		$study_fields.=',forms.model as form_model, surveys.data_class_id, surveys.year_start,surveys.year_end, surveys.thumbnail';
		$study_fields.=',surveys.repositoryid as repositoryid, surveys.link_da, repositories.title as repo_title, surveys.created,surveys.changed,surveys.total_views,surveys.total_downloads,surveys.varcount';
		$study_fields.=',surveys.ts_dimensions,surveys.ts_frequency,surveys.ts_data_count';
		$study_fields.=',surveys.abstract';
		$study_fields.=',tsdb.id as ts_db_study_id, tsdb.title as ts_db_title';

		//add ranking if keywords are not empty
		if(!empty($study)){
			$study_fields.=', '.$study. ' as rank_';
		}

		//the sort keys, read to start the next or previous page from
		if ($paging->select_sql()!=='') {
			$study_fields.=', '.$paging->select_sql();
		}

		//study search (row page only; the total match count is a separate lean COUNT query below)
		$this->ci->db->select($study_fields,FALSE);
		$this->ci->db->from('surveys');
		$this->ci->db->join('forms','surveys.formid=forms.formid','left');
		$this->ci->db->join('repositories','surveys.repositoryid=repositories.repositoryid','left');
		$this->ci->db->join('timeseries_db_links tdbl','tdbl.series_id=surveys.id AND tdbl.is_primary=1','left');
		$this->ci->db->join('surveys tsdb','tsdb.idno=tdbl.db_idno AND tsdb.type=\'timeseriesdb\' AND tsdb.published=1','left');
		$this->ci->db->where('surveys.published',1);

		$this->apply_paging($paging, $limit, $offset);

		if ($where!='') {
			$this->ci->db->where($where, NULL, FALSE);
		}

		$query=$this->ci->db->get();
		
		if ($query){
			//result to array
			$this->search_result=$query->result_array();
		}
		else{
			//some error occured
			return FALSE;
		}
		
		//get total surveys in db (cached)
		$this->total_surveys=$this->count_total_published();

		//total search result count: same WHERE as the row query, but no display joins, no sort, no rank column.
		//Exact (studies are few); with no filter and no keyword it is the catalog total.
		if ($where==='') {
			$this->search_found_rows=$this->total_surveys;
		} else {
			$this->search_found_rows=(int) $this->cached_count('study_found', $this->count_parts(), function () use ($where) {
				return $this->count_surveys_with_where($where);
			});
		}

		list($this->search_result, $paging_fields)=$paging->finish($this->search_result, $this->search_found_rows);

		//combine into one array
		$result['found']=$this->search_found_rows;
		$result['total']=$this->total_surveys;
		$result['limit']=$limit;
		$result['offset']=$paging->offset();
		$result['rows']=$this->search_result;		
		$result['citations']=$this->get_survey_citation();
		// standing in for Solr (search_fallback), every search lands here: the counts are always cached
		$result['search_counts_by_type']=$this->cached_count('counts_by_type', $this->count_parts(), function () {
			return $this->search_counts_by_type();
		}, $this->search_fallback);

		// standing in for Solr, the cards go without their variable match counts: a count over the variables for
		// every page is the cost to spare while the database carries Solr's load
		if ($result['found']>0 && !$this->search_fallback){
				//attach variable match counts to each study card
				$id_list=array_column($this->search_result, "id");

				if(count($id_list)>0){
						$variables_by_study=$this->search_variable_counts($id_list,$this->study_keywords);
						if(!empty($variables_by_study)){
								foreach($this->search_result as $idx=>$row)
								{
										if(array_key_exists($row['id'],$variables_by_study)){
												$this->search_result[$idx]['var_found']=$variables_by_study[$row['id']]['var_found'];
										}
								}
						}
				}

				$result['rows']=$this->search_result;
		}

		return $result + $paging_fields;
	}

	/**
	 * The paging of a study search: its sort as seek keys, the id last (equal values page in a stable order).
	 * Relevance (rank_) has no cursor: its pages stop at max_offset.
	 *
	 * @param string $sort_by    a column of $sort_allowed_fields (rank_ when sorted by relevance)
	 * @param string $sort_order ASC|DESC
	 */
	protected function study_paging($sort_by, $sort_order, $limit)
	{
		$dir=strtolower($sort_order)==='desc' ? 'desc' : 'asc';
		$str=function($col, $d) { return array('expr'=>"COALESCE($col, '')", 'dir'=>$d, 'type'=>'str'); };
		$int=function($col, $d) { return array('expr'=>"COALESCE($col, 0)", 'dir'=>$d, 'type'=>'int'); };

		switch ($sort_by) {
			case 'surveys.nation':
				$keys=array($str('surveys.nation', $dir), $int('surveys.year_start', 'desc'), $str('surveys.title', 'asc'), $int('surveys.total_views', 'desc'));
				break;
			case 'surveys.title':
				$keys=array($str('surveys.title', $dir), $int('surveys.year_start', 'desc'), $str('surveys.nation', 'asc'), $int('surveys.total_views', 'desc'));
				break;
			case 'surveys.year_start':
				$keys=array($int('surveys.year_start', $dir), $str('surveys.nation', 'asc'), $str('surveys.title', 'asc'), $int('surveys.total_views', 'desc'));
				break;
			case 'surveys.total_views':
			case 'surveys.created':
			case 'surveys.changed':
				$keys=array($int($sort_by, $dir));
				break;
			default: // rank_
				$keys=array(array('expr'=>'rank_', 'dir'=>$dir, 'type'=>'str'));
		}
		$keys[]=array('expr'=>'surveys.id', 'dir'=>'asc', 'type'=>'int');

		return $this->db_paging('studies', $keys, $limit, $sort_by!=='rank_');
	}

	/**
	 * Count published surveys matching current sidebar filters (no keyword constraint).
	 * Includes the active dataset-type tab filter when set.
	 */
	public function count_filter_universe()
	{
		return $this->count_surveys_with_filters(true, false);
	}

	/**
	 * Total published surveys in the active repository (or entire catalog when central).
	 */
	public function count_total_published()
	{
		$repository = $this->_build_repository_query();

		return (int) $this->cached_count('study_total', array((string) $repository), function () use ($repository) {
			return $this->count_published_in($repository);
		}, true);
	}

	/** Published surveys in a repository (a _build_repository_query() clause; '' = the whole catalog). */
	protected function count_published_in($repository)
	{
		$this->ci->db->select('count(*) as rowcount');
		$this->ci->db->where('published', 1);

		if ($repository !== '' && $repository !== FALSE) {
			$this->ci->db->where($repository, FALSE, FALSE);
		}

		$row = $this->ci->db->get('surveys')->row_array();

		return (int) ($row['rowcount'] ?? 0);
	}

	/**
	 * Whether the keyword restricts the search at all. A keyword that is too short, too long or only noise words
	 * is dropped by _build_study_query(), which then matches every study; drivers that combine the keyword search
	 * with another ranking must not treat that as "everything matches the keyword".
	 */
	public function has_usable_keyword()
	{
		$keywords = str_replace(array('"',"'"), '', (string) $this->study_keywords);
		if (strlen($keywords) < 3 || strlen($keywords) > 100) {
			return false;
		}

		return $this->parse_fulltext_keywords($keywords) !== '';
	}

	/**
	 * Which of the given studies match the keyword and pass the sidebar filters (everything except the dataset-type
	 * tab), whatever their relevance.
	 *
	 * @param int[] $ids
	 * @return int[]
	 */
	public function keyword_matching_ids(array $ids)
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if (empty($ids) || !$this->has_usable_keyword()) {
			return array();
		}

		$where = $this->_build_search_where_sql(false, true, false);

		$this->ci->db->select('surveys.id', FALSE);
		$this->ci->db->from('surveys');
		$this->ci->db->join('forms', 'surveys.formid=forms.formid', 'left');
		$this->ci->db->where('surveys.published', 1);
		$this->ci->db->where_in('surveys.id', $ids);
		if ($where !== '') {
			$this->ci->db->where($where, NULL, FALSE);
		}

		return array_map('intval', array_column($this->ci->db->get()->result_array(), 'id'));
	}

	/**
	 * Which of the given studies pass the sidebar filters (everything except the keyword and the dataset-type
	 * tab), and their types.
	 *
	 * @param int[] $ids
	 * @return array<int, string> study id => surveys.type
	 */
	public function filtered_study_types(array $ids)
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if (empty($ids)) {
			return array();
		}

		$where = $this->_build_search_where_sql(false, false, false);

		$this->ci->db->select('surveys.id, surveys.type', FALSE);
		$this->ci->db->from('surveys');
		$this->ci->db->join('forms', 'surveys.formid=forms.formid', 'left');
		$this->ci->db->where('surveys.published', 1);
		$this->ci->db->where_in('surveys.id', $ids);
		if ($where !== '') {
			$this->ci->db->where($where, NULL, FALSE);
		}

		$types = array();
		foreach ($this->ci->db->get()->result_array() as $row) {
			$types[(int) $row['id']] = (string) $row['type'];
		}

		return $types;
	}

	/**
	 * @param bool $include_type Apply active dataset-type tab filter
	 * @param bool $include_study Apply keyword/fulltext filter
	 */
	protected function count_surveys_with_filters($include_type = true, $include_study = true)
	{
		return $this->count_surveys_with_where($this->_build_search_where_sql($include_type, $include_study));
	}

	/**
	 * Lean COUNT(*) of published surveys for a prebuilt WHERE fragment.
	 *
	 * Only joins what the filters can reference: forms (dtype -> forms.formid). The repositories and
	 * timeseries joins used by the row query are display-only and are deliberately left out.
	 *
	 * @param string $where Combined SQL WHERE fragment from _build_search_where_sql()
	 * @return int
	 */
	protected function count_surveys_with_where($where)
	{
		$this->ci->db->select('count(*) as rowcount', FALSE);
		$this->ci->db->from('surveys');
		$this->ci->db->join('forms', 'surveys.formid=forms.formid', 'left');
		$this->ci->db->where('surveys.published', 1);

		if ($where !== '' && $where !== FALSE && $where !== NULL) {
			$this->ci->db->where($where, NULL, FALSE);
		}

		$row = $this->ci->db->get()->row_array();

		return (int) ($row['rowcount'] ?? 0);
	}

	/**
	 * @param bool $include_type
	 * @param bool $include_study
	 * @return string Combined SQL WHERE fragment (without leading WHERE)
	 */
	protected function _build_search_where_sql($include_type = true, $include_study = true, $include_excluded = true)
	{
		$type = $include_type ? $this->_build_dataset_type_query() : false;
		$study = $include_study ? $this->_build_study_query() : false;
		$topics = $this->_build_topics_query();
		$countries = $this->_build_countries_query();
		$regions = $this->_build_regions_query();
		$tags = $this->_build_tags_query();
		$collections = $this->_build_collections_query();
		$years = $this->_build_years_query();
		$repository = $this->_build_repository_query();
		$dtype = $this->_build_dtype_query();
		$data_classification = $this->_build_data_classification_query();
		$database = $this->_build_database_query();
		$sid = $this->_build_sid_query();
		$created = $this->_build_created_query();
		$countries_iso3 = $this->_build_countries_iso3_query();
		$excluded = $include_excluded ? $this->_build_exclude_sid_query() : false;

		$where_list = array(
			$study, $topics, $countries, $years, $repository, $collections, $dtype, $database,
			$sid, $countries_iso3, $created, $data_classification, $tags, $type, $regions, $excluded,
		);

		$where_list = array_merge($where_list, $this->_build_user_facet_queries());

		$where = '';

		foreach ($where_list as $stmt) {
			if ($stmt === FALSE || $stmt === '') {
				continue;
			}
			$where .= ($where === '' ? '' : "\r\n AND ") . $stmt;
		}

		return $where;
	}


	/**
	 * 
	 * Get search counts by dataset type
	 * 
	 */
	public function search_counts_by_type()
	{		
		//the tab counts describe the whole result, so the excluded studies are still counted
		$where = $this->_build_search_where_sql(false, true, false);
			
		//study search
		$this->ci->db->select("surveys.type, count(surveys.type) as total",FALSE);
		$this->ci->db->from('surveys');
		$this->ci->db->join('forms','surveys.formid=forms.formid','left');
		$this->ci->db->join('repositories','surveys.repositoryid=repositories.repositoryid','left');
		$this->ci->db->where('surveys.published',1);
		$this->ci->db->group_by('surveys.type');	
		
		if ($where!='') {
			$this->ci->db->where($where, NULL, FALSE);
		}
	
		$query=$this->ci->db->get();
		$output=array();
				
		if ($query){
			$query=$query->result_array();

			foreach($query as $row){
				$output[$row['type']]=$row['total'];
			}
		}
		else{
			//some error occured
			return FALSE;
		}
		
		return $output;
	}



	/**
	 * 
	 * 
	 * Parse mysql fulltext search keywords
	 * 
	 */
	function parse_fulltext_keywords($keywords){

		//remove fulltext operators
		$text = preg_replace('/[+><\(\)~\"@]+/', ' ', $keywords);
		$text = preg_replace('/[-]+/', '-', $text);
		$text = preg_replace('/[*]+/', '*', $text);

		#remove noise words 
		$noise_words=(array)$this->ci->config->item("noise_words");
		$text= explode(" ",$text);
		$words=array_diff($text,$noise_words);


		$prefixes=array(
			'-',
			'+'
		);
				
		$output=array();

		foreach($words as $word){
			$word=$this->quote_keyword($word);
			$prefix=substr($word,0,1);

			//has prefix?
			if(in_array($prefix,$prefixes) && strlen(trim($word))>3){
				$output[]=$word;
			}else{
				//add prefix for 3 letter keywords
				if(strlen($word)==3){
					if(isset($this->ci->db->prefix_short_words) && $this->ci->db->prefix_short_words==true){
						$word='_'.$word;
					}
				}

				if (strlen($word)>2){
					$output[]='+'.$word;//default AND
				}
			}			
		}

		return implode("",$output);
	}

	function quote_keyword($keyword)
	{
		$keyword=trim($keyword);
		
		if (strlen(trim($keyword))<3){
			return $keyword;
		}

		$prefixes=array(
			'-',
			'+'
		);

		$prefix=substr($keyword,0,1);

		if(!in_array($prefix,$prefixes)){
			$prefix='';
		}

		//check keyword includes dashes?
		if (strpos($keyword, '-') !== false || strpos($keyword, '.') !== false){
			$keyword='"'.$keyword.'"';
		}

		return $prefix.$keyword;
	}

	
	/**
	 * Resolve published survey IDs matching an exact IDNO or alias (case-insensitive),
	 * within current sidebar filters (no keyword/fulltext constraint).
	 *
	 * @param string $keyword Single search token
	 * @return int[]
	 */
	public function resolve_idno_alias_survey_ids($keyword)
	{
		$token_lower = strtolower(trim((string) $keyword));
		if ($token_lower === '') {
			return array();
		}

		$saved_kw = $this->study_keywords;
		$this->study_keywords = '';
		$where = $this->_build_search_where_sql(true, false);
		$this->study_keywords = $saved_kw;

		$exact = $this->ci->db->escape($token_lower);
		$idno_clause = '(LOWER(surveys.idno) = ' . $exact
			. ' OR surveys.id IN (SELECT sid FROM survey_aliases WHERE LOWER(alternate_id) = ' . $exact . '))';

		$this->ci->db->select('surveys.id');
		$this->ci->db->from('surveys');
		$this->ci->db->join('forms', 'surveys.formid=forms.formid', 'left');
		$this->ci->db->join('repositories', 'surveys.repositoryid=repositories.repositoryid', 'left');
		$this->ci->db->where('surveys.published', 1);
		$this->ci->db->where($idno_clause, null, false);
		if ($where !== '') {
			$this->ci->db->where($where, null, false);
		}

		$rows = $this->ci->db->get()->result_array();

		return array_values(array_unique(array_map('intval', array_column($rows, 'id'))));
	}

	/**
	 * Study search limited to a set of survey IDs (filters preserved, no keyword search).
	 *
	 * @param int[] $ids
	 * @param int $limit
	 * @param int $offset
	 * @return array
	 */
	public function search_for_survey_ids(array $ids, $limit, $offset)
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if (empty($ids)) {
			return array(
				'found' => 0,
				'total' => 0,
				'limit' => $limit,
				'offset' => $offset,
				'rows' => array(),
				'citations' => array(),
				'search_counts_by_type' => array(),
			);
		}

		$params = is_array($this->params) ? $this->params : array();
		$params['study_keywords'] = '';
		$params['variable_keywords'] = '';
		$params['sid'] = implode(',', $ids);

		$driver_class = get_class($this);
		$scoped = new $driver_class($params);
		return $scoped->search($limit, $offset);
	}

	/**
	* Build study search
	*/
	protected function _build_study_query()
	{
		$study_keywords=$this->study_keywords;
		$study_keywords=str_replace(array('"',"'"), '',$study_keywords);

		if(strlen($study_keywords)<3 || strlen($study_keywords)>100){
			return false;
		}

		//fulltext index name
		$study_fulltext_index='surveys.keywords, surveys.var_keywords';
		$keywords=explode(" ",$study_keywords);
		$study_keywords=$this->parse_fulltext_keywords($study_keywords);

		if(count($keywords)==1){//search for keywords + idno/alias (exact, case-insensitive)
			$token_lower = strtolower(trim((string) $this->study_keywords));
			$exact = $this->ci->db->escape($token_lower);
			$alias_sql = 'surveys.id IN (SELECT sid FROM survey_aliases WHERE LOWER(alternate_id) = ' . $exact . ')';
			$sql=sprintf(
				'( MATCH(%s) AGAINST(%s IN BOOLEAN MODE) OR LOWER(surveys.idno)=%s OR %s)',
				$study_fulltext_index,
				$this->ci->db->escape($study_keywords),
				$exact,
				$alias_sql
			);
		}else{
			$sql=sprintf('( MATCH(%s) AGAINST(%s IN BOOLEAN MODE))',$study_fulltext_index,$this->ci->db->escape($study_keywords));
		}
		
		return $sql;
	}

			
	protected function _build_variable_query()
	{
		$variable_keywords = is_string($this->variable_keywords) ? trim($this->variable_keywords) : '';
		if ($variable_keywords === '' || strlen($variable_keywords) < 3) {
			$variable_keywords = is_string($this->study_keywords) ? trim($this->study_keywords) : '';
		}
		$variable_keywords=str_replace(array('"',"'"), '',$variable_keywords);

		if(strlen($variable_keywords)<3 || strlen($variable_keywords)>100){
			return false;
		}

		$variable_keywords=$this->parse_fulltext_keywords($variable_keywords);

		//cleaned list of variable fields array
		$variable_fields=$this->variable_fields();		

		$tmp_where=array();
		
		if (strlen($variable_keywords) >= 3){
			//get fulltext index name
			$fulltext_index=$this->get_variable_search_field(TRUE);

			//FULLTEXT
			$tmp_where[]=sprintf('MATCH(%s) AGAINST (%s IN BOOLEAN MODE)','v.'.$fulltext_index,$this->ci->db->escape($variable_keywords));
		}	
				
		if (!empty($tmp_where)){
			return '('.implode(' OR ',$tmp_where).')';
		}
		
		return FALSE;
	}


	/**
	 * WHERE clauses (on surveys.id) for the custom facets in the search parameters: one per
	 * facet, values any-of. Used by the study and the variable search.
	 *
	 * @return string[]
	 */
	protected function _build_user_facet_queries()
	{
		$out = array();
		foreach ($this->user_facets as $fc) {
			if (array_key_exists($fc['name'], $this->params)) {
				$facet_query = $this->_build_facet_query($fc['name'], $this->params[$fc['name']]);
				if ($facet_query) {
					$out[] = $facet_query;
				}
			}
		}
		return $out;
	}

	protected function _build_facet_query($facet_name,$values)
	{
		if (empty($values)){
			return false;
		}

		// a comma-separated string (the search API passes the parameter as given) or an array
		$values = is_array($values) ? $values : explode(',', (string) $values);
		$values = array_values(array_filter(array_map('trim', $values), 'strlen'));
		if (empty($values)) {
			return false;
		}
		foreach($values  as $idx=>$value){
			if(!empty($value)){
				$values[$idx]=$this->ci->db->escape($value);
			}
		}

		$values= implode(',',$values);

		if ($values!=''){
			return sprintf('surveys.id in (select sid from survey_facets where term_id in (%s))',$values);
		}
		
		return FALSE;
	}

	
	/**
	*
	* build where for topics
	*/
	protected function _build_topics_query()
	{
		$topics=$this->topics;//must always be an array

		if (!is_array($topics))
		{
			return FALSE;
		}
		
		//remove topics that are not numeric
		$topics_clean=array();
		foreach($topics as $topic)
		{
			if (is_numeric($topic) )
			{
				$topics_clean[]=$topic;
			}	
		}
		
		if ( count($topics_clean)>0)
		{
			$topics=implode(',',$topics_clean);
		}
		else
		{
			return FALSE;
		}
		
		//topics
		if ($topics!='')
		{
			return sprintf('surveys.id in (select sid from survey_topics where tid in (%s) )',$topics);
		}
		
		return FALSE;
	}
	
	//returns country IDs by country names
	function get_country_id_by_name($country_names=array())
	{
		$this->ci->db->select("countryid");
		$this->ci->db->where_in('name',$country_names);
		$query= $this->ci->db->get('countries')->result_array();
		
		if (!$query)
		{
			return array();
		}
		
		$output=NULL;
		
		foreach($query as $country)
		{
			$output[]=$country['countryid'];
		}
		
		return $output;
	}


	protected function _build_dataset_type_query()
	{
		$types=(array)$this->type;//must always be an array

		if (!is_array($types)){
			return FALSE;
		}
		
		$types_list=array();
				
		foreach($types  as $type){
			if(!empty($type) && strtolower((string)$type)!=='all'){
				$types_list[]=$this->ci->db->escape($type);
			}
		}

		$types= implode(',',$types_list);

		if ($types!=''){
			return sprintf('(surveys.type in (%s))',$types);
		}
		
		return FALSE;
	}



	protected function _build_tags_query()
	{
		$tags=(array)$this->tags;//must always be an array

		if (!is_array($tags)){
			return FALSE;
		}
		
		$tags_list=array();
				
		foreach($tags  as $tag){
			if(!empty($tag)){
				$tags_list[]=$this->ci->db->escape($tag);
			}
		}

		$tags= implode(',',$tags_list);

		if ($tags!=''){
			return sprintf('surveys.id in (select sid from survey_tags where tag in (%s))',$tags);
		}
		
		return FALSE;
	}


	/**
	*
	* build where for nations
	*/
	protected function _build_countries_query()
	{
		//accepts country IDs, names, ISO2/ISO3 codes and aliases, in any mix.
		//unresolvable values fail closed (no results) rather than dropping the filter.
		$countries=Catalog_country_resolver::resolve($this->countries);

		if (empty($countries))
		{
			//no country filter requested
			return FALSE;
		}

		return sprintf(
			'surveys.id in (select sid from survey_countries where cid in (%s))',
			implode(',', array_map('intval', $countries))
		);
	}


	/**
	*
	* build where for regions
	*/
	protected function _build_regions_query()
	{
		$regions=$this->regions;//must always be an array

		if (!is_array($regions)){
			return FALSE;
		}
		
		if ( !count($regions)>0){
			return false;
		}

		foreach($regions as $idx=>$region){
			if(!is_numeric($region)){
				unset($regions[$idx]);
			}
		}
		
		$regions= implode(',',$regions);

		if ($regions!=''){
			return sprintf('surveys.id in (select sid from region_countries
				inner join survey_countries on region_countries.country_id=survey_countries.cid
					where region_countries.region_id in (%s))',$regions);
		}

		//values were supplied but none were valid — fail closed
		return Catalog_filter_guard::NO_MATCH;
	}


    /**
     *
     * build where countries by iso3 code
     */
    protected function _build_countries_iso3_query()
    {
        if (trim($this->country_iso3)=="")
        {
            return FALSE;
        }

        $countries=explode(",",$this->country_iso3);

        if (!is_array($countries))
        {
            return FALSE;
        }

        $countries_list=array();
        foreach($countries  as $country_code)
        {
            if (strlen(trim($country_code))==3) {
                //escape country names for db
                $countries_list[] = $this->ci->db->escape($country_code);
            }
        }

        if ( count($countries_list)>0)
        {
            $countries= implode(',',$countries_list);
        }
        else
        {
            //codes were supplied but none were a usable ISO3 value — fail closed
            return Catalog_filter_guard::NO_MATCH;
        }

        if ($countries!='')
        {
            return sprintf('surveys.id in (select survey_countries.sid from countries
                inner join survey_countries  on countries.countryid=survey_countries.cid  where countries.iso in (%s))',$countries);
        }

        return Catalog_filter_guard::NO_MATCH;
    }
	
	protected function _normalize_year_range()
	{
		$from = (int) $this->from;
		$to   = (int) $this->to;

		if ($from > 0 && $to > 0 && $from > $to) {
			$this->from = $to;
			$this->to   = $from;
		}
	}

	protected function _build_years_query()
	{
		$this->_normalize_year_range();

		$from=(integer)$this->from;
		$to=(integer)$this->to;

		if ($from==0 && $to>0){
			return sprintf('surveys.id in (select sid from survey_years where data_coll_year > 0 and data_coll_year <= %s)',$to);
		}

		if ($from>0 && $to==0){
			return sprintf('surveys.id in (select sid from survey_years where data_coll_year >= %s)',$from);
		}

		if ($from>0 && $to>0){
			return sprintf('surveys.id in (select sid from survey_years where data_coll_year between %s and %s)',$from, $to);
		}
		
		return FALSE;
	}
	
	protected function _build_sid_query()
	{
		$raw=trim((string)$this->sid);

		if ($raw==='')
		{
			//no sid filter requested
			return FALSE;
		}

		$sid=explode(",",$raw);

		$sid_list=array();
		foreach($sid as $item)
		{
			if (is_numeric($item))
			{
				$sid_list[]=$item;
			}
		}

		if (count($sid_list)>0)
		{
			return sprintf('surveys.id in (%s)',implode(",",$sid_list));
		}

		//ids were supplied but none were numeric — fail closed
		return Catalog_filter_guard::NO_MATCH;
	}

	/**
	 * Studies to leave out of the rows and of found (exclude_sid), as an SQL condition. The caller has
	 * already shown them elsewhere, e.g. as a block pinned above the search result.
	 */
	protected function _build_exclude_sid_query()
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', (array) $this->exclude_sid))));
		if (empty($ids)) {
			return FALSE;
		}

		return sprintf('surveys.id NOT IN (%s)', implode(',', $ids));
	}

	protected function _build_created_query()
	{
		$created_range=explode("-",$this->created);
		
		if(empty($created_range)){
			return false;
		}

		$created_start=strtotime($created_range[0]);

		if (empty($created_start)){
			return false;
		}

		if (isset($created_range[1]) && strtotime($created_range[1])){
			$created_end= + strtotime($created_range[1]) + 86399;
		}
		else{
			$created_end= $created_start + 86399;
		}		

		$query=null;
		$query[]=sprintf('surveys.created >= %s ',$created_start);

		if (!empty($created_end)){
			$query[]=sprintf('surveys.created < %s ',$created_end);
		}

		if (!empty($query)){
			return "(" . implode (" AND ",$query) . ")";
		}

		return false;
	}

	

	protected function _build_collections_query()
	{	
		$params=$this->collections;

		if ($params === null || $params === false || $params === '') {
			return FALSE;
		}
		if (!is_array($params)) {
			$params = array($params);
		}
		
		$param_list=array();

		foreach($params  as $param)
		{
			if ($param === null || $param === '') {
				continue;
			}
			$param_list[]=$this->ci->db->escape($param);
		}

		if ( count($param_list)>0)
		{
			$params= implode(',',$param_list);
		}
		else
		{
			return FALSE;
		}

		if ($params!='')
		{
			// Primary repo on surveys OR secondary links in survey_repos (not all installs populate both).
			return sprintf(
				'(surveys.repositoryid in (%1$s) OR surveys.id in (select sid from survey_repos where survey_repos.repositoryid in (%1$s)))',
				$params
			);
		}
		
		return FALSE;	
	}
		
	/**
	*
	* Get the fulltext index or concatenated fields for searching for variables
	*/	
	function get_variable_search_field($is_fulltext=TRUE)
	{
		$index=array();
		
		$variable_fields=$this->variable_fields();

		
		//select which index to use
		if( in_array('name',$variable_fields) )
		{
			$index[]='name';
		}
		if( in_array('labl',$variable_fields) )
		{
			$index[]='labl';
		}
		if( in_array('qstn',$variable_fields) )
		{
			$index[]='qstn';
		}
		if( in_array('catgry',$variable_fields) )
		{
			$index[]='catgry';
		}
		
		if (empty($index))
		{
			$index[]='name,v.labl,v.qstn,v.catgry,v.keywords';
		}

		if ($is_fulltext==TRUE)	
		{
			//fulltext
			return implode(',',$index);
		}
		else
		{	
			//concatenated fields
			return 'concat(' . implode(",' ',",$index) .')';
		}
	}

	/*
	* setup variable fields 
	*
	* Note: sets a variable field to search on. If no field selected by the user, selects the default field.
	* 		the function will always return an array of variable field(s)
	*/
	function variable_fields()
	{
		$vf=$this->variable_fields;

		if (!is_array($vf))
		{
			//default search field if nothing is selected
			return array('labl,qstn,catgry,keywords');
		}
		
		$tmp=NULL;
		foreach($vf as $field)
		{
			if (in_array($field,$this->variable_allowed_fields))
			{
				$tmp[]=$field;
			}
		}
	
		//no allowed fields found	
		if ($tmp==NULL)
		{
			return array('labl,qstn,catgry,keywords');
		}
		else
		{
			return $tmp;
		}		
	}

	/**
	*
	* returns an array of surveys with citations
	*
	*/
	function get_survey_citation()
	{
		if (!is_array($this->search_result))
		{
			return FALSE;
		}
		else if (count($this->search_result)==0)
		{
			return FALSE;
		}
		
		//build a list of survey IDs
		foreach($this->search_result as $row)
		{
			$survey_id_list[]=$row['id'];
		}
						
		$surveys=implode(',',$survey_id_list);
		$this->ci->db->select('sid,count(sid) as total');	
		$this->ci->db->where("sid in ($surveys)");
		$this->ci->db->group_by('sid');	
		$query=$this->ci->db->get('survey_citations');
		
		if ($query)
		{
			$citation_rows=$query->result_array();
						
			$result=array();
			
			foreach($citation_rows as $row)
			{
				$result[$row['sid']]=$row['total'];
			}
			return $result;
		}
		
		return FALSE;
	}

	//search on variables
	public function vsearch($limit = 15, $offset = 0)
	{
		//sort allowed fields for the variable view
		$sortable_fields=array('name','labl','title','nation');

		$sort_by=in_array($this->sort_by,$sortable_fields) ? $this->sort_by : 'title';
		$sort_order=in_array($this->sort_order,$this->sort_allowed_order) ? $this->sort_order : 'ASC';

		$paging=$this->variable_paging($sort_by, $sort_order, $limit);
		$paging->begin($this->cursor, $offset);

		$variable=$this->_build_variable_query();
		$countries=$this->_build_countries_query();
		$years=$this->_build_years_query();
		$collections=$this->_build_collections_query();
		$repository=$this->_build_repository_query();
		$dtype=$this->_build_dtype_query();
		$dataset_type=$this->_build_dataset_type_query();
		$tags=$this->_build_tags_query(); // the variables of the studies with the tags

		$where_list=array($variable, $countries, $years, $collections, $repository, $dtype, $dataset_type, $tags);

		// custom facets filter the variables by their study
		$where_list=array_merge($where_list, $this->_build_user_facet_queries());

		$where='';
		foreach($where_list as $stmt)
		{
			if ($stmt===FALSE || $stmt==='') {
				continue;
			}
			$where .= ($where==='' ? '' : "\r\n AND ") . $stmt;
		}

		$this->ci->db->select(
			'v.uid, v.name, v.labl, v.qstn, v.vid, v.fid, df.file_name, v.sid,'
			. ' surveys.title AS title, surveys.idno, surveys.nation,'
			. ' surveys.year_start, surveys.year_end, surveys.authoring_entity'
			. ($paging->select_sql()!=='' ? ', '.$paging->select_sql() : ''),
			FALSE
		);
		$this->ci->db->join('surveys', 'v.sid = surveys.id','inner');
		$this->ci->db->join('data_files df', 'df.sid = v.sid AND df.file_id = v.fid', 'left'); // the file's name
		if ($dtype !== FALSE && $dtype !== '') {
			$this->ci->db->join('forms', 'surveys.formid = forms.formid', 'left');
		}
		$this->ci->db->where('surveys.published',1);
		$this->apply_paging($paging, $limit, $offset);
		if ($where!=='') {
			$this->ci->db->where($where, NULL, FALSE);
		}

		$result=$this->ci->db->get("variables as v")->result_array();

		//total match count: same WHERE and filter joins as above, no sort; capped (catalog_db_count_cap), and with no
		//filter and no keyword the catalog total
		if ($where==='') {
			$found_rows=(int) $this->get_total_variable_count();
			$found_capped=false;
		} else {
			list($found_rows, $found_capped)=$this->cached_count('variable_found', $this->count_parts(), function () use ($where, $dtype) {
				return $this->vsearch_count_capped($where, $dtype);
			});
		}

		list($result, $paging_fields)=$paging->finish($result, $found_rows, $found_capped);

		$tmp['found']=$found_rows;
		$tmp['total']=$this->get_total_variable_count();
		$tmp['limit']=$limit;
		$tmp['offset']=$paging->offset();
		$tmp['rows']=$result;
		return $tmp + $paging_fields;
	}

	/**
	 * Lean COUNT(*) for the catalog-wide variable search.
	 *
	 * @param string       $where Combined WHERE fragment built in vsearch()
	 * @param string|false $dtype Data-access-type clause; when set the forms join is required
	 * @return int
	 */
	protected function vsearch_count($where, $dtype = FALSE)
	{
		$this->ci->db->select('count(*) as rowcount', FALSE);
		$this->ci->db->from('variables as v');
		$this->ci->db->join('surveys', 'v.sid = surveys.id', 'inner');
		if ($dtype !== FALSE && $dtype !== '') {
			$this->ci->db->join('forms', 'surveys.formid = forms.formid', 'left');
		}
		$this->ci->db->where('surveys.published', 1);
		if ($where !== '') {
			$this->ci->db->where($where, NULL, FALSE);
		}

		$row = $this->ci->db->get()->row_array();

		return (int) ($row['rowcount'] ?? 0);
	}

	/**
	 * The vsearch() match count, up to catalog_db_count_cap.
	 *
	 * @return array{0: int, 1: bool} [count, whether it stopped at the cap]
	 */
	protected function vsearch_count_capped($where, $dtype = FALSE)
	{
		$this->ci->db->select('1 AS one', FALSE);
		$this->ci->db->from('variables as v');
		$this->ci->db->join('surveys', 'v.sid = surveys.id', 'inner');
		if ($dtype !== FALSE && $dtype !== '') {
			$this->ci->db->join('forms', 'surveys.formid = forms.formid', 'left');
		}
		$this->ci->db->where('surveys.published', 1);
		if ($where !== '') {
			$this->ci->db->where($where, NULL, FALSE);
		}

		return $this->capped_count($this->ci->db->get_compiled_select());
	}

	/** Published variables in the catalog (cached for catalog_db_totals_cache_seconds). */
    function get_total_variable_count()
    {
        return (int) $this->cached_count('variable_total', array(), function () {
            $result=$this->ci->db->query('select count(*) as total from variables where sid in (select id from surveys where published=1)')->row_array();
            return (int) $result['total'];
        }, true);
    }

	//search for variables for a single survey
	public function v_quick_search($sid=NULL,$limit=50,$offset=0)
	{
		//sort allowed fields for the variable view
		$sortable_fields=array('name','labl');

		$sort_by=in_array($this->sort_by,$sortable_fields) ? $this->sort_by : 'name';
		$sort_order=in_array($this->sort_order,$this->sort_allowed_order) ? $this->sort_order : 'ASC';

		$variable=$this->_build_variable_query();
				
		//array of all options
		$where_list=array($variable);
		
		//create combined where clause
		$where='';
		
		foreach($where_list as $stmt)
		{
			if ($stmt===FALSE || $stmt==='') {
				continue;
			}
			$where .= ($where==='' ? '' : "\r\n AND ") . $stmt;
		}
		
		if ($where=='') {
			return ['found'=>0,'total'=>0,'limit'=>$limit,'offset'=>$offset,'rows'=>[]];
		}

		//search
		$this->ci->db->limit($limit, $offset);
		$this->ci->db->select("v.uid,v.name,v.labl,v.vid,v.qstn,v.fid,df.file_name", FALSE);
		$this->ci->db->join('data_files df', 'df.sid = v.sid AND df.file_id = v.fid', 'left'); // the file's name
		$this->ci->db->order_by($sort_by, $sort_order);
		$this->ci->db->order_by('v.uid', 'ASC'); // equal names or labels page in a stable order
		$this->ci->db->where($where, NULL, FALSE);
		$this->ci->db->where('v.sid', $sid);

		$result = $this->ci->db->get("variables as v")->result_array();

		//matching rows for this study (separate lean count, no sort/limit)
		$this->ci->db->select('count(*) as rowcount', FALSE);
		$this->ci->db->where($where, NULL, FALSE);
		$this->ci->db->where('sid', $sid);
		$found_row = $this->ci->db->get('variables as v')->row_array();
		$found     = (int) ($found_row['rowcount'] ?? 0);

		$this->ci->db->where('sid', $sid);
		$total = $this->ci->db->count_all_results('variables');

		return [
			'found'  => $found,
			'total'  => $total,
			'limit'  => $limit,
			'offset' => $offset,
			'rows'   => $result,
		];
	}

	function _build_repository_query()
	{
		$repo=(string)$this->repo;

		if ($repo!='' && $repo!='central')
		{
			$e = $this->ci->db->escape($repo);
			// Primary repo on surveys OR secondary links (same pattern as _build_collections_query); no survey_repos join required.
			return sprintf(
				'(surveys.repositoryid = %1$s OR surveys.id IN (SELECT sid FROM survey_repos WHERE survey_repos.repositoryid = %1$s))',
				$e
			);
		}
		return FALSE;
	}

	function _build_dtype_query()
	{
		$dtypes=$this->dtype;

		if (!is_array($dtypes) || count($dtypes)<1){
			return FALSE;
		}

		foreach($dtypes as $key=>$value){
			if (!is_numeric($value)){
				unset($dtypes[$key]);
			}
		}
		
		$types_str=implode(",",$dtypes);

		if ($types_str!=''){
			return sprintf(' forms.formid in (%s)',$types_str);
		}

		//values were supplied but none were valid — fail closed
		return Catalog_filter_guard::NO_MATCH;
	}


	function _build_data_classification_query()
	{
		$data_classifications=$this->data_class;

		if (!is_array($data_classifications) || count($data_classifications)<1){
			return FALSE;
		}

		foreach($data_classifications as $key=>$value){
			if (!is_numeric($value)){
				unset($data_classifications[$key]);
			}
		}
		
		$types_str=implode(",",$data_classifications);

		if ($types_str!=''){
			return sprintf(' surveys.data_class_id in (%s)',$types_str);
		}

		//values were supplied but none were valid — fail closed
		return Catalog_filter_guard::NO_MATCH;
	}


	protected function _build_database_query()
	{
		$idnos = (array) $this->database;

		$escaped = array();
		foreach ($idnos as $idno) {
			$idno = trim((string) $idno);
			if ($idno !== '') {
				$escaped[] = $this->ci->db->escape($idno);
			}
		}

		if (empty($escaped)) {
			return FALSE;
		}

		return sprintf(
			'surveys.id IN (SELECT series_id FROM timeseries_db_links WHERE db_idno IN (%s))',
			implode(',', $escaped)
		);
	}


	/**
	 * Returns variable match counts per survey for the current keyword,
	 * used to populate the "N variables found" badge on study cards.
	 *
	 * @param  array  $id_list   Survey IDs from current search result page
	 * @param  string $keywords  The study keyword string
	 * @return array|false       [sid => ['var_found' => N, 'sid' => sid], ...]
	 */
	function search_variable_counts($id_list, $keywords)
	{
			$keywords=trim($keywords);
			$keywords=str_replace(array('"',"'"), '',$keywords);

			if(strlen($keywords)<3 || strlen($keywords)>100){
					return false;
			}

			if(!is_array($id_list) || empty($id_list)){
					return false;
			}

			$keywords=$this->parse_fulltext_keywords($keywords);

			if (strlen($keywords) <= 3){
					return false;
			}

			$fulltext_index=$this->get_variable_search_field(TRUE);
			$where=sprintf('MATCH(%s) AGAINST (%s IN BOOLEAN MODE)',$fulltext_index,$this->ci->db->escape($keywords));

			$sql='select count(*) as var_found,sid from variables v where ';
			$sql.=$where;
			$sql.=' AND sid in ('. implode(',', array_map('intval', $id_list)). ') ';
			$sql.='group by sid;';

			$result=$this->ci->db->query($sql)->result_array();
			$output=array();
			foreach($result as $row){
					$output[$row['sid']]=$row;
			}
			return $output;
	}


}// END Search class

/* End of file Catalog_search_mysql.php */
/* Location: ./application/libraries/Catalog_search_mysql.php */