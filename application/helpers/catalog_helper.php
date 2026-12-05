<?php defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Public catalog search UI mode: classic (PHP) or vue (same /catalog URL).
 *
 * @return string 'classic'|'vue'
 */
function catalog_public_search_ui()
{
	$CI =& get_instance();
	$ui = $CI->config->item('catalog_public_search_ui');
	if ($ui === false || $ui === null || $ui === '') {
		return 'classic';
	}
	$ui = strtolower(trim((string) $ui));
	return ($ui === 'vue') ? 'vue' : 'classic';
}

/**
 * Base URL for the public catalog search/browse UI (not study detail pages).
 *
 * @param string|null $repositoryid Collection repository ID, or null/central for root
 * @return string
 */
function catalog_search_url($repositoryid = null)
{
	$repo = trim((string) $repositoryid);
	if ($repo === '' || strtolower($repo) === 'central') {
		return site_url('catalog');
	}

	return site_url('catalog/' . rawurlencode($repo));
}

/**
 * Whether catalog search debug payloads may be exposed to clients or verbose logs.
 *
 * The debug settings are site-wide, so the payloads (request bodies, engine internals) are only shown to a signed-in
 * user who may view the semantic search dashboard; every other visitor gets the plain result.
 */
function catalog_search_debug_enabled()
{
	$CI =& get_instance();
	$CI->config->load('nada_ai');
	$enabled = filter_var($CI->config->item('nada_ai_debug'), FILTER_VALIDATE_BOOLEAN);

	return $enabled && catalog_search_debug_viewer();
}

/**
 * Whether semantic search debugging is on for this request: the nada_ai_debug setting, for a user allowed to
 * see the debug payloads (see catalog_search_debug_enabled()).
 */
function nada_ai_debug_enabled()
{
	$CI =& get_instance();
	$CI->config->load('nada_ai');

	return filter_var($CI->config->item('nada_ai_debug'), FILTER_VALIDATE_BOOLEAN) && catalog_search_debug_viewer();
}

/**
 * Whether catalog search is served by NADA-AI (search_engine = nada_ai).
 */
function nada_ai_search_enabled()
{
	$CI =& get_instance();
	$CI->load->library('search_engine_resolver');

	return $CI->search_engine_resolver->uses_nada_ai();
}

/**
 * Whether NADA-AI serves catalog search and the site says its embedding model matches queries across languages
 * (the nada_ai_multilingual setting).
 */
function nada_ai_multilingual_search()
{
	$CI =& get_instance();

	return nada_ai_search_enabled() && $CI->config->item('nada_ai_multilingual') === 'yes';
}

/**
 * The home page's example searches (config/home_search.php), only when NADA-AI serves search.
 *
 * ``examples``: up to 5 phrases for "Try:". When the model is multilingual they show that other languages work: two
 * in the visitor's language (home_search_language when there are none in it), then the first phrase of each other
 * language. Otherwise all of them are in home_search_language. ``typed``: when multilingual, the first phrase of each
 * language, the visitor's first, for the search box to type out. Each phrase is ``{text, lang, dir}``, its direction
 * from iso_languages.php.
 *
 * @return array{examples: array<int, array<string, string>>, typed: array<int, array<string, string>>}
 */
function home_search_phrases()
{
	$result = array('examples' => array(), 'typed' => array());
	if (!nada_ai_search_enabled()) {
		return $result;
	}

	$CI =& get_instance();
	$CI->config->load('home_search', true);
	$CI->load->helper('display_template');
	$iso = display_template_iso_languages();

	$by_lang = array();
	foreach ((array) $CI->config->item('home_search_phrases', 'home_search') as $phrase) {
		$lang = strtolower(trim((string) (isset($phrase['lang']) ? $phrase['lang'] : '')));
		$text = trim((string) (isset($phrase['text']) ? $phrase['text'] : ''));
		if ($lang === '' || $text === '') {
			continue;
		}
		$dir = isset($iso[$lang]['direction']) && $iso[$lang]['direction'] === 'rtl' ? 'rtl' : 'ltr';
		$by_lang[$lang][] = array('text' => $text, 'lang' => $lang, 'dir' => $dir);
	}

	$site_lang = strtolower((string) $CI->config->item('home_search_language', 'home_search'));
	$visitor_lang = display_template_normalize_lang((string) $CI->config->item('language'), false);

	if (!nada_ai_multilingual_search()) {
		$result['examples'] = array_slice(isset($by_lang[$site_lang]) ? $by_lang[$site_lang] : array(), 0, 5);
		return $result;
	}

	$shown = isset($by_lang[$visitor_lang]) ? $visitor_lang : $site_lang;
	$result['examples'] = array_slice(isset($by_lang[$shown]) ? $by_lang[$shown] : array(), 0, 2);
	foreach ($by_lang as $lang => $phrases) {
		if ($lang !== $shown && count($result['examples']) < 5) {
			$result['examples'][] = $phrases[0];
		}
	}
	if (isset($by_lang[$visitor_lang])) {
		$result['typed'][] = $by_lang[$visitor_lang][0];
	}
	foreach ($by_lang as $lang => $phrases) {
		if ($lang !== $visitor_lang) {
			$result['typed'][] = $phrases[0];
		}
	}
	return $result;
}

/**
 * Whether the current user may see search debug payloads: signed in with the search index 'view' permission
 * (admins have it).
 */
function catalog_search_debug_viewer()
{
	$CI =& get_instance();
	if (!$CI->session->userdata('user_id')) {
		return false;
	}

	return $CI->acl_manager->user_has_access('search_index', 'view');
}

/**
 * Remove driver debug blobs from browse/API search results unless debug is enabled.
 *
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function catalog_browse_sanitize_search_result(array $result)
{
	if (!catalog_search_debug_enabled()) {
		unset($result['debug']);
	}
	return $result;
}

/**
 * A variable search paging error, as the API reports it, or null for any other error.
 *
 *   cursor_invalid    — the cursor is not one of this search (unreadable, edited, another sort or page size):
 *                       start again from the first page.
 *   page_out_of_range — a page past max_offset rows asked by number: page further with next_cursor.
 *
 * @return array{error_code: string, message: string, max_offset?: int}|null
 */
function catalog_search_paging_error(Exception $e)
{
	if ($e instanceof Search_cursor_exception) {
		return array('error_code' => 'cursor_invalid', 'message' => $e->getMessage());
	}
	if ($e instanceof Search_page_out_of_range_exception) {
		return array(
			'error_code' => 'page_out_of_range',
			'message'    => $e->getMessage(),
			'max_offset' => $e->max_offset,
		);
	}
	if (!($e instanceof Semantic_search_api_exception)) {
		return null;
	}
	$code = $e->error_code();
	if ($code === 'cursor_invalid') {
		return array(
			'error_code' => 'cursor_invalid',
			'message'    => 'The cursor does not belong to this search; start again from the first page.',
		);
	}
	if ($code === 'offset_out_of_range') {
		$max = $e->response['error']['details']['max_offset'] ?? null;
		$out = array(
			'error_code' => 'page_out_of_range',
			'message'    => 'Pages past the first ' . ($max !== null ? (int) $max . ' ' : '')
				. 'results are reached with next_cursor, not by page number.',
		);
		if ($max !== null) {
			$out['max_offset'] = (int) $max;
		}
		return $out;
	}
	return null;
}

/**
 * The page number of a variable search result: the requested one, or worked out from the offset of a page reached by
 * cursor (for display only).
 */
function catalog_search_result_page(array $result, $requested_page)
{
	if (($result['paging'] ?? 'offset') === 'cursor' && !empty($result['limit'])) {
		return intdiv((int) ($result['offset'] ?? 0), (int) $result['limit']) + 1;
	}
	return (int) $requested_page;
}

/**
 * Default catalog browse query values (mirrors frontend catalogQuery.js).
 *
 * @return array<string, int|string>
 */
function catalog_browse_default_query()
{
	return array(
		'sk' => '',
		'tab_type' => '',
		'type' => '',
		'collection' => '',
		'region' => '',
		'dtype' => '',
		'data_class' => '',
		'database' => '',
		'country' => '',
		'tag' => '',
		'from' => '',
		'to' => '',
		'sort_by' => '',
		'sort_order' => '',
		'page' => 1,
		'ps' => 15,
		'view' => '',
		'vk' => '',
		'vf' => '',
		'image_view' => '',
		'cursor' => '',
	);
}

/**
 * Parse current request query into normalized catalog browse state.
 *
 * @return array<string, int|string>
 */
function catalog_browse_parse_request_query()
{
	$CI =& get_instance();
	$defaults = catalog_browse_default_query();
	$out = $defaults;

	foreach ($defaults as $key => $def) {
		$raw = $CI->input->get($key);
		if ($raw === false || $raw === null || $raw === '') {
			continue;
		}
		if ($key === 'page') {
			$out['page'] = max(1, (int) $raw);
		} elseif ($key === 'ps') {
			$out['ps'] = (int) $raw ?: 15;
		} else {
			$out[$key] = (string) $raw;
		}
	}

	$from = (int) $out['from'];
	$to = (int) $out['to'];
	if ($from > 0 && $to > 0 && $from > $to) {
		$out['from'] = (string) $to;
		$out['to'] = (string) $from;
	}

	$CI->load->model('Facet_model');
	foreach ($CI->Facet_model->select_all() as $facet) {
		if (($facet['facet_type'] ?? '') !== 'user') {
			continue;
		}
		$name = $facet['name'] ?? '';
		if ($name === '') {
			continue;
		}
		$raw = $CI->input->get($name);
		if ($raw !== false && $raw !== null && $raw !== '') {
			$out[$name] = (string) $raw;
		}
	}

	return $out;
}

/**
 * Serialize browse query omitting defaults (mirrors serializeRouteQuery).
 *
 * @param array<string, int|string>|null $query
 * @return array<string, string>
 */
function catalog_browse_serialize_query($query = null)
{
	$query = $query ?? catalog_browse_parse_request_query();
	$defaults = catalog_browse_default_query();
	$out = array();

	foreach ($defaults as $key => $def) {
		$val = isset($query[$key]) ? $query[$key] : $def;
		if ($val !== $def && $val !== '' && $val !== null) {
			$out[$key] = (string) $val;
		}
	}

	foreach ($query as $key => $val) {
		if (array_key_exists($key, $defaults)) {
			continue;
		}
		if ($val !== '' && $val !== null) {
			$out[$key] = (string) $val;
		}
	}

	ksort($out);
	return $out;
}

/**
 * Stable fingerprint for matching SSR bootstrap to the current URL query.
 */
function catalog_browse_query_fingerprint($query = null)
{
	$serialized = catalog_browse_serialize_query($query);
	if ($serialized === array()) {
		return '{}';
	}
	return json_encode($serialized, JSON_UNESCAPED_UNICODE);
}

/**
 * Build query string for catalog pagination links.
 *
 * @param int $page
 * @param array<string, int|string>|null $query
 * @return string
 */
function catalog_browse_pagination_query_string($page, $query = null)
{
	$params = catalog_browse_serialize_query($query);
	unset($params['cursor']); // a page-number link never continues a cursor (the search would follow the cursor)
	if ($page > 1) {
		$params['page'] = (string) $page;
	} else {
		unset($params['page']);
	}
	if ($params === array()) {
		return '';
	}
	return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Full catalog browse URL for a pagination page.
 *
 * @param int $page
 * @param string|null $repositoryid
 * @return string
 */
function catalog_browse_page_url($page, $repositoryid = null)
{
	$qs = catalog_browse_pagination_query_string($page);
	$base = catalog_search_url($repositoryid);
	return $qs === '' ? $base : $base . '?' . $qs;
}

/**
 * Merge featured studies ahead of result rows on page 1 (mirrors Vue mergeFeaturedRows).
 *
 * @param array<string, mixed> $bootstrap
 * @return array<int, array<string, mixed>>
 */
function catalog_browse_merge_featured_rows(array $bootstrap)
{
	$result = isset($bootstrap['result']) && is_array($bootstrap['result']) ? $bootstrap['result'] : array();
	$rows = isset($result['rows']) && is_array($result['rows']) ? $result['rows'] : array();
	$featured = isset($bootstrap['featured_studies']) && is_array($bootstrap['featured_studies'])
		? $bootstrap['featured_studies']
		: array();

	$page = isset($result['page']) ? (int) $result['page'] : 1;
	if ($page > 1 || ($bootstrap['search_type'] ?? '') === 'variable' || $featured === array()) {
		return $rows;
	}

	$featured_ids = array();
	foreach ($featured as $study) {
		if (isset($study['id'])) {
			$featured_ids[$study['id']] = true;
		}
	}

	$merged = array();
	foreach ($featured as $study) {
		$study['featured'] = true;
		$merged[] = $study;
	}
	foreach ($rows as $row) {
		$id = isset($row['id']) ? $row['id'] : null;
		if ($id === null || !isset($featured_ids[$id])) {
			$merged[] = $row;
		}
	}

	return $merged;
}

/**
 * Simple year range label for SSR study cards.
 *
 * @param array<string, mixed> $row
 * @return string
 */
function catalog_browse_ssr_year_range(array $row)
{
	$start = isset($row['year_start']) ? trim((string) $row['year_start']) : '';
	$end = isset($row['year_end']) ? trim((string) $row['year_end']) : '';
	if ($start === '' && $end === '') {
		return '';
	}
	if ($start !== '' && $end !== '' && $start !== $end) {
		return $start . '–' . $end;
	}
	return $start !== '' ? $start : $end;
}

/**
 * Variable label for SSR (mirrors CatalogVariableResultsList variableTitle).
 *
 * @param array<string, mixed> $row
 * @return string
 */
function catalog_browse_ssr_variable_title(array $row)
{
	$parts = array();
	if (!empty($row['name'])) {
		$parts[] = trim((string) $row['name']);
	}
	if (!empty($row['labl'])) {
		$labl = trim((string) $row['labl']);
		if ($labl !== '' && !in_array($labl, $parts, true)) {
			$parts[] = $labl;
		}
	}
	if ($parts !== array()) {
		return implode(' - ', $parts);
	}
	return !empty($row['labl']) ? (string) $row['labl'] : (!empty($row['name']) ? (string) $row['name'] : '');
}

/**
 * Study metadata line for variable SSR rows.
 *
 * @param array<string, mixed> $row
 * @return string
 */
function catalog_browse_ssr_variable_study_meta(array $row)
{
	$parts = array();
	if (!empty($row['nation'])) {
		$parts[] = trim((string) $row['nation']);
	}
	$years = catalog_browse_ssr_year_range($row);
	if ($years !== '') {
		$parts[] = $years;
	}
	if (!empty($row['idno'])) {
		$parts[] = trim((string) $row['idno']);
	}
	if (!empty($row['authoring_entity'])) {
		$parts[] = trim((string) $row['authoring_entity']);
	}
	return implode(' · ', $parts);
}

/**
 * Thumbnail URL for a repository/collection card.
 *
 * @param array<string, mixed> $repo
 * @return string
 */
function collection_card_thumbnail_url($repo)
{
	if (!empty($repo['thumbnail']) && is_file(FCPATH . $repo['thumbnail'])) {
		return base_url() . $repo['thumbnail'];
	}
	return base_url() . 'files/icon-blank.png';
}

/**
 * Thumbnail URL for a study, or null when it has none or the file is missing.
 *
 * @param array<string, mixed> $study
 * @return string|null
 */
function study_thumbnail_url($study)
{
	if (empty($study['thumbnail'])) {
		return null;
	}
	$file = 'files/thumbnails/' . basename($study['thumbnail']);
	if (!is_file(FCPATH . $file)) {
		return null;
	}
	return base_url() . $file . (isset($study['changed']) ? '?v=' . $study['changed'] : '');
}

/**
 * Collection card (home page, collections index, etc.).
 *
 * @param array<string, mixed>|object $repo
 * @return void
 */
function render_collection_card($repo)
{
	if (is_object($repo)) {
		$repo = (array) $repo;
	}

	$repo_url = site_url('catalog/' . $repo['repositoryid']);
	$short_text = isset($repo['short_text']) ? trim(strip_tags($repo['short_text'])) : '';
	?>
	<div class="col-md-6 mb-4">
		<a class="home-featured-card home-featured-card--collection" href="<?php echo $repo_url; ?>" title="<?php echo html_escape($repo['title']); ?>">
			<span class="home-featured-card-media">
				<img src="<?php echo collection_card_thumbnail_url($repo); ?>" alt="" loading="lazy">
			</span>
			<div class="home-featured-card-content">
				<h3 class="home-featured-card-title"><?php echo html_escape($repo['title']); ?></h3>
				<?php if ($short_text !== ''): ?>
					<p class="home-featured-card-desc"><?php echo html_escape($short_text); ?></p>
				<?php endif; ?>
				<?php if (isset($repo['surveys_found']) && $repo['surveys_found'] > 0): ?>
					<span class="home-card-chip">
						<i class="fas fa-database" aria-hidden="true"></i>
						<?php echo number_format($repo['surveys_found']); ?> datasets
					</span>
				<?php endif; ?>
			</div>
		</a>
	</div>
	<?php
}

/**
 * Record catalog searches in the search log (sitelogs, logtype 'search') after the search ran, with its outcome:
 * results found, the engine asked, how long it took, and the status:
 *   ok        the engine answered
 *   fallback  another engine answered (Solr down: the database; nada-ai unavailable)
 *   paging    a page or cursor the search could not serve (page_out_of_range, cursor_invalid)
 *   failed    the search failed ($error); also written to the error log (catalog_search_log_failure())
 * One row per keyword ($keywords: section => text, e.g. 'catalog-sk' => 'health'); none without keywords.
 *
 * @param array          $keywords section => keywords
 * @param array|null     $result   the search result (found, search_fallback, semantic_fallback)
 * @param string         $engine   database | solr | nada_ai
 * @param float          $started  microtime(true) before the search
 * @param Throwable|null $error    the search failed with it
 */
function catalog_search_log(array $keywords, $result, $engine, $started, $error = null)
{
	$CI =& get_instance();
	if (!isset($CI->db_logger) || !isset($CI->event_logger)) {
		return;
	}
	if ($error !== null) {
		$status = ($error instanceof Exception && catalog_search_paging_error($error) !== null) ? 'paging' : 'failed';
	} elseif (!empty($result['search_fallback']) || !empty($result['semantic_fallback'])) {
		$status = 'fallback';
	} else {
		$status = 'ok';
	}
	$found = (is_array($result) && isset($result['found'])) ? (int) $result['found'] : null;
	$outcome = array(
		'engine'      => (string) $engine,
		'duration_ms' => (int) round((microtime(true) - $started) * 1000),
		'status'      => $status,
	);
	foreach ($keywords as $section => $text) {
		$text = trim((string) $text);
		if ($text === '') {
			continue;
		}
		try {
			$CI->event_logger->log_search($text, $section, $found, $outcome);
		} catch (Throwable $e) {
			// the search log never fails the search
			log_message('error', 'Search log: ' . $e->getMessage());
		}
	}
}

/**
 * Write a failed catalog search to the error log (log_message 'error'; logs/ when log_threshold >= 1). Not for the
 * paging answers (a page past the limit, a cursor of another search): those are answers, not failures.
 *
 * @param string    $where       e.g. 'catalog browse', 'api/catalog/search'
 * @param string    $engine      database | solr | nada_ai
 * @param string    $search_type study | variable
 * @param string    $keywords    the keywords, if any
 * @param Throwable $e
 */
function catalog_search_log_failure($where, $engine, $search_type, $keywords, $e)
{
	if ($e instanceof Exception && catalog_search_paging_error($e) !== null) {
		return;
	}
	$clean = function ($text, $max) {
		// one line: no line breaks or control characters from the request in the log
		$text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $text);
		return mb_substr(trim($text), 0, $max);
	};
	$CI =& get_instance();
	$uri = isset($CI->uri) ? $CI->uri->uri_string() : '';
	log_message('error', sprintf('Catalog search failed (%s, %s search, engine %s, keywords "%s", %s): %s: %s at %s:%d',
		$where, $search_type, $engine, $clean($keywords, 100), $clean($uri, 200), get_class($e),
		$clean($e->getMessage(), 500), $e->getFile(), $e->getLine()));
}
