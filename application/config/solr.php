<?php
/**
 * Solr Configuration
 * 
 * Configuration for Solr search integration and schema management
 */

// Connection settings. NADA_SOLR_HOST, NADA_SOLR_PORT and NADA_SOLR_CORE override them (a Docker Solr, a test core).
$config['solr_host'] = getenv('NADA_SOLR_HOST') ?: "localhost";
$config['solr_port'] = getenv('NADA_SOLR_PORT') ?: "8983";
$config['solr_collection'] = getenv('NADA_SOLR_CORE') ?: "nada";

// Background reindex in the NADA worker (Admin > Solr, "In the background"): seconds per slice. Each slice is a
// job; a restart of the worker repeats at most one slice, and a cancel takes effect after it. 0 = one batch per slice.
$config['solr_worker_slice_seconds'] = 30;

// Timeout settings (in seconds)
$config['solr_timeout'] = 300; // indexing: 5 minutes for large variable batches (CLI, admin batch import)
$config['solr_connect_timeout'] = 10; // 10 seconds connection timeout
// Index updates made inside a web request (publish, edit a study): seconds per Solr request. A failed one is recorded
// as failed in the index queue (search_index_queue) instead of holding the request for solr_timeout.
$config['solr_inline_timeout'] = 60;
// Catalog searches: a stuck Solr must not hold web requests (and the IIS FastCGI queue) for minutes.
$config['solr_search_timeout'] = 10;

// When Solr cannot be reached, times out or answers 404/5xx, the catalog search is served by the database search
// ('database'; result field search_fallback, database facets in the sidebar), or the error is shown ('error').
// After a failure the database serves for solr_outage_retry_seconds without trying Solr (no wait on a down Solr).
// Database paging limits: config/catalog_search.php.
$config['solr_on_outage'] = 'database';
$config['solr_outage_retry_seconds'] = 30;

// Tags and custom facets filter a variable search through the studies they match (two steps, no join): the study
// id lists are cached for this many seconds, so a change to a study's tags or facet values shows in the variable
// search after up to this long.
$config['solr_study_filter_cache_seconds'] = 300;

// Index changes become visible within this many milliseconds (Solr commitWithin). NADA sends no explicit commits
// from web requests: each one opens a new searcher, and many in a row (bulk publish, imports) exhaust Solr's heap.
$config['solr_commit_within_ms'] = 10000;

// Paging. Pages are reached by number for the first solr_max_offset results; past them a browse (no keyword) continues
// by cursor (next_cursor/prev_cursor, Solr cursorMark), and a keyword search stops (refine the search). Solr sorts and
// holds start+rows results for every page, so unbounded offsets let crawlers exhaust its heap.
$config['solr_max_offset'] = 1000;
// Previous-page marks a cursor carries. Past them, "previous" goes back to the first page reached by cursor.
$config['solr_cursor_history'] = 20;

// Keyword limits: characters (longer input is cut) and terms (extra terms are dropped). Each term becomes one clause
// per query field, and Solr refuses a query of more than maxBooleanClauses (1024 by default) clauses.
$config['solr_keywords_max_length'] = 300;
$config['solr_keywords_max_terms'] = 24;

// Most values one filter (countries, tags, ...) may carry; extra values are dropped.
$config['solr_filter_max_values'] = 200;

// Sidebar facet counts from Solr for each search (facet_mode dynamic), like nada-ai's. Needs the facet fields below
// (repo_ids, tags_str, topics, ts_databases) in the schema and the studies re-indexed: until then the search falls back
// to the database facets and logs why.
$config['solr_dynamic_facets'] = true;
// Most values counted per facet (nada-ai: studies_facet_size).
$config['solr_facet_size'] = 500;

// Debug mode
$config['solr_debug'] = false;


// EDisMax query options for survey/document search
$config['solr_edismax_options'] = array(
    'qf' => 'title^20.0 nation^20.0 authoring_entity idno^40 keywords abstract methodology var_keywords^15.0',
    'pf' => 'title^20.0 nation^20.0 authoring_entity idno^40 keywords abstract methodology var_keywords^15.0',
    'mm' => '2<90%',
    'ps' => '0',
    'qs' => '0',
    'tie' => '0.5',
    'bq' => '',
    'bf' => ''
);

// EDisMax query options for variable search
$config['solr_edismax_variable_options'] = array(
    'qf' => 'var_label^20.0 var_name^20.0 var_categories var_question var_study_title var_study_nation var_study_idno^30',
    'pf' => 'var_label^20.0 var_name^20.0 var_categories var_question var_study_title var_study_nation var_study_idno^30',
    'mm' => '1',
    'ps' => '0',
    'qs' => '0',
    'tie' => '0.5',
    'bq' => '',
    'bf' => ''
);

// Variable indexing configuration
$config['solr_variable_include_survey_metadata'] = true;

// Survey metadata fields to embed in variable documents: the small fields variable search filters, sorts and matches
// on. The study's abstract, methodology, keywords and authoring entity are not copied: variable search does not search
// them, and copying them to every variable made the index many times larger.
$config['solr_survey_metadata_fields'] = array(
    'title',
    'nation',
    'idno',
    'year_start',
    'year_end',
    'dataset_type',
    'repositories',
    'countries',
    'regions',
    'formid'
);

/**
 * Solr Schema Field Definitions
 * Used by Solr_schema_manager to programmatically manage schema
 */
$config['solr_schema_fields'] = array(
    // Variable fields with var_ prefix
    'variable_fields' => array(
        array(
            'name' => 'var_name',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'var_label',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'var_question',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'var_categories',
            'type' => 'string',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false
        ),
        array(
            'name' => 'var_survey_id',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'var_uid',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'vid',
            'type' => 'string',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'fid',
            'type' => 'string',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        // The study's title, nation and idno on its variable documents: searched, not stored (the variable view reads
        // them from the database). Study documents keep title, nation and idno, stored.
        array(
            'name' => 'var_study_title',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false
        ),
        array(
            'name' => 'var_study_nation',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false
        ),
        array(
            'name' => 'var_study_idno',
            'type' => 'text_general',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false
        ),
        // A hash of the study copy on a variable document: a partial study update compares it (sync_variable_study_fields)
        array(
            'name' => 'var_study_hash',
            'type' => 'string',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false,
            'docValues' => true
        ),
        // Sortable name and label for the variable view (lowercased, first 200 characters; string with docValues)
        array(
            'name' => 'var_name_sort',
            'type' => 'string',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'var_label_sort',
            'type' => 'string',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false,
            'docValues' => true
        )
    ),
    
    // Survey document fields (doctype=1) - comprehensive schema for actual survey documents
    // Also used for fields embedded in variable documents (denormalized model)
    'survey_document_fields' => array(
        // Core identification fields
        array(
            'name' => 'doctype',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'survey_uid',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'idno',
            'type' => 'text_general',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'doi',
            'type' => 'string',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        // Text fields
        array(
            'name' => 'title',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        // Sortable version of title for sorting (string type with docValues)
        array(
            'name' => 'title_sort',
            'type' => 'string',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'nation',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        // Sortable version of nation for sorting (string type with docValues)
        array(
            'name' => 'nation_sort',
            'type' => 'string',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'authoring_entity',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'abstract',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'keywords',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false
        ),
        array(
            'name' => 'methodology',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false
        ),
        // Date/Year fields
        array(
            'name' => 'year_start',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'year_end',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'years',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => true,
            'docValues' => true
        ),
        // Repository fields
        array(
            'name' => 'repositoryid',
            'type' => 'string',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'repo_title',
            'type' => 'string',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'repositories',
            'type' => 'text_general',
            'indexed' => true,
            'stored' => true,
            'multiValued' => true
        ),
        // Classification fields
        array(
            'name' => 'dataset_type',
            'type' => 'string',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'formid',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'form_model',
            'type' => 'string',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        // Multi-valued classification fields
        array(
            'name' => 'countries',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => true,
            'docValues' => true
        ),
        array(
            'name' => 'regions',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => true,
            'docValues' => true
        ),
        // Data classification filter (surveys.data_class_id)
        array(
            'name' => 'data_class_id',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        // Tag filter (survey_tags.tag). Uses the 'lowercase' type (KeywordTokenizer +
        // LowerCaseFilter): the whole tag is one token, so multi-word tags stay intact, and
        // matching is case-insensitive to match the DB drivers, where `tag IN (...)` runs
        // under a case-insensitive collation. Not docValues — that is invalid on a TextField.
        array(
            'name' => 'tags',
            'type' => 'lowercase',
            'indexed' => true,
            'stored' => true,
            'multiValued' => true
        ),
        // Status and metadata fields
        array(
            'name' => 'published',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'created',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'changed',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        // Statistics fields
        array(
            'name' => 'varcount',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'total_views',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'total_downloads',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        // Display fields
        array(
            'name' => 'thumbnail',
            'type' => 'string',
            'indexed' => false,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'link_da',
            'type' => 'string',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'var_keywords',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false
        ),
        // Facet fields (dynamic sidebar counts). Exact values with docValues: `repositories` and `tags` are text
        // fields, tokenized or lowercased for filtering, so their values cannot be counted as the sidebar shows them.
        array(
            'name' => 'repo_ids',
            'type' => 'string',
            'indexed' => true,
            'stored' => false,
            'multiValued' => true,
            'docValues' => true
        ),
        array(
            'name' => 'tags_str',
            'type' => 'string',
            'indexed' => true,
            'stored' => false,
            'multiValued' => true,
            'docValues' => true
        ),
        // survey_topics.tid (topic filter)
        array(
            'name' => 'topics',
            'type' => 'pint',
            'indexed' => true,
            'stored' => false,
            'multiValued' => true,
            'docValues' => true
        ),
        // timeseries_db_links.db_idno (timeseries database filter)
        array(
            'name' => 'ts_databases',
            'type' => 'string',
            'indexed' => true,
            'stored' => false,
            'multiValued' => true,
            'docValues' => true
        )
    ),

    // Citation document fields (doctype=3)
    // Fields already defined in survey_document_fields (doctype, doi, title, title_sort,
    // abstract, keywords, published) are shared and not repeated here.
    'citation_fields' => array(
        // Identification
        array(
            'name' => 'citation_id',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'citation_uuid',
            'type' => 'string',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        // Searchable text
        array(
            'name' => 'authors',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        // Sortable authors (string with docValues — required for Solr sort)
        array(
            'name' => 'cit_authors_sort',
            'type' => 'string',
            'indexed' => true,
            'stored' => false,
            'multiValued' => false,
            'docValues' => true
        ),
        array(
            'name' => 'notes',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'organization',
            'type' => 'text_en',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        // Filterable / sortable
        array(
            'name' => 'ctype',
            'type' => 'string',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'pub_date',
            'type' => 'pint',
            'indexed' => true,
            'stored' => true,
            'multiValued' => false,
            'docValues' => true
        ),
        // Display fields
        array(
            'name' => 'subtitle',
            'type' => 'string',
            'indexed' => false,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'volume',
            'type' => 'string',
            'indexed' => false,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'issue',
            'type' => 'string',
            'indexed' => false,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'edition',
            'type' => 'string',
            'indexed' => false,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'place_publication',
            'type' => 'string',
            'indexed' => false,
            'stored' => true,
            'multiValued' => false
        ),
        array(
            'name' => 'publisher',
            'type' => 'string',
            'indexed' => false,
            'stored' => true,
            'multiValued' => false
        ),
    )
);

// Dynamic fields for custom user facets
// Format: fq_* where * is the facet name
// Type: pint (positive integer) - stores numeric term IDs
// Example: fq_topic, fq_region, etc.

/**
 * XML Schema Reference (Backup for Manual Setup)
 * 
 * Use this XML schema when the Schema API is unavailable or for manual schema setup.
 * Copy the relevant sections to your Solr managed-schema.xml file.
 * 
 * Location: {solr_home}/{collection}/conf/managed-schema.xml
 */

$config['solr_xml_schema_reference'] = <<<'XML'
<!--
  Custom Field Type: text_en_var
  Specialized text analysis for variable keywords (removes numbers and short words)
-->
<fieldType name="text_en_var" class="solr.TextField" positionIncrementGap="100">
    <analyzer type="index">
        <tokenizer class="solr.StandardTokenizerFactory"/>
        <filter class="solr.StopFilterFactory" words="lang/stopwords_en.txt" ignoreCase="true"/>
        <filter class="solr.LowerCaseFilterFactory"/>
        <filter class="solr.EnglishPossessiveFilterFactory"/>
        <filter class="solr.KeywordMarkerFilterFactory" protected="protwords.txt"/>
        <filter class="solr.PorterStemFilterFactory"/>
        <!-- Remove all numeric values except when numbers are part of text -->
        <filter class="solr.PatternReplaceFilterFactory" pattern="\b([0-9]+)\b" replacement="" replace="all" />
        <!-- Remove strings with length <3 -->
        <filter class="solr.PatternReplaceFilterFactory" pattern="\b\w{1,2}\b" replacement="" replace="all" />
    </analyzer>
    <analyzer type="query">
        <tokenizer class="solr.StandardTokenizerFactory"/>
        <filter class="solr.SynonymFilterFactory" expand="true" ignoreCase="true" synonyms="synonyms.txt"/>
        <filter class="solr.StopFilterFactory" words="lang/stopwords_en.txt" ignoreCase="true"/>
        <filter class="solr.LowerCaseFilterFactory"/>
        <filter class="solr.EnglishPossessiveFilterFactory"/>
        <filter class="solr.KeywordMarkerFilterFactory" protected="protwords.txt"/>
        <filter class="solr.PorterStemFilterFactory"/>
    </analyzer>
</fieldType>

<!-- Variable Fields (var_ prefix) -->
<field name="var_name" type="text_en" indexed="true" stored="true" multiValued="false"/>
<field name="var_label" type="text_en" indexed="true" stored="true" multiValued="false"/>
<field name="var_question" type="text_en" indexed="true" stored="true" multiValued="false"/>
<field name="var_categories" type="string" indexed="true" stored="false" multiValued="false"/>
<field name="var_survey_id" type="pint" indexed="true" stored="true" multiValued="false" docValues="true"/>
<field name="var_uid" type="pint" indexed="true" stored="true" multiValued="false" docValues="true"/>
<field name="vid" type="string" indexed="true" stored="true" multiValued="false"/>
<field name="fid" type="string" indexed="true" stored="true" multiValued="false"/>

<!-- Survey Document Fields (doctype=1) -->
<field name="doctype" type="pint" indexed="true" stored="true" multiValued="false"/>
<field name="survey_uid" type="pint" indexed="true" stored="true" multiValued="false" docValues="true"/>
<field name="idno" type="text_general" indexed="true" stored="true" multiValued="false"/>
<field name="doi" type="string" indexed="true" stored="true" multiValued="false"/>
<field name="title" type="text_en" indexed="true" stored="true" multiValued="false"/>
<field name="nation" type="text_en" indexed="true" stored="true" multiValued="false"/>
<field name="authoring_entity" type="text_en" indexed="true" stored="true" multiValued="false"/>
<field name="keywords" type="text_en" indexed="true" stored="false" multiValued="false"/>
<field name="methodology" type="text_en" indexed="true" stored="false" multiValued="false"/>
<field name="year_start" type="pint" indexed="true" stored="true" multiValued="false" docValues="true"/>
<field name="year_end" type="pint" indexed="true" stored="true" multiValued="false" docValues="true"/>
<field name="years" type="pint" indexed="true" stored="true" multiValued="true" docValues="true"/>
<field name="repositoryid" type="string" indexed="true" stored="true" multiValued="false"/>
<field name="repo_title" type="string" indexed="true" stored="true" multiValued="false"/>
<field name="repositories" type="text_general" indexed="true" stored="true" multiValued="true"/>
<field name="dataset_type" type="string" indexed="true" stored="true" multiValued="false"/>
<field name="formid" type="pint" indexed="true" stored="true" multiValued="false"/>
<field name="form_model" type="string" indexed="true" stored="true" multiValued="false"/>
<field name="countries" type="pint" indexed="true" stored="true" multiValued="true" docValues="true"/>
<field name="regions" type="pint" indexed="true" stored="true" multiValued="true" docValues="true"/>
<field name="published" type="pint" indexed="true" stored="true" multiValued="false"/>
<field name="created" type="pint" indexed="true" stored="true" multiValued="false" docValues="true"/>
<field name="changed" type="pint" indexed="true" stored="true" multiValued="false" docValues="true"/>
<field name="varcount" type="pint" indexed="true" stored="true" multiValued="false"/>
<field name="total_views" type="pint" indexed="true" stored="true" multiValued="false" docValues="true"/>
<field name="total_downloads" type="pint" indexed="true" stored="true" multiValued="false" docValues="true"/>
<field name="thumbnail" type="string" indexed="false" stored="true" multiValued="false"/>
<field name="link_da" type="string" indexed="true" stored="true" multiValued="false"/>
<field name="var_keywords" type="text_en" indexed="true" stored="false" multiValued="false"/>
<field name="data_class_id" type="pint" indexed="true" stored="true" multiValued="false" docValues="true"/>
<field name="tags" type="lowercase" indexed="true" stored="true" multiValued="true"/>

<!-- Facet fields (dynamic sidebar counts) -->
<field name="repo_ids" type="string" indexed="true" stored="false" multiValued="true" docValues="true"/>
<field name="tags_str" type="string" indexed="true" stored="false" multiValued="true" docValues="true"/>
<field name="topics" type="pint" indexed="true" stored="false" multiValued="true" docValues="true"/>
<field name="ts_databases" type="string" indexed="true" stored="false" multiValued="true" docValues="true"/>

<!-- Additional fields for citations and other document types -->
<field name="abstract" type="text_en" indexed="true" stored="true" multiValued="false"/>
<field name="citation_id" type="pint" indexed="true" stored="true" multiValued="false"/>
<field name="citation_uuid" type="text_general" indexed="true" stored="true" multiValued="false"/>

<!-- Dynamic field for custom user facets (fq_*) -->
<dynamicField name="fq_*" type="pint" indexed="true" stored="true" multiValued="true"/>
XML;