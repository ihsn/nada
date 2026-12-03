<?php defined('BASEPATH') OR exit('No direct script access allowed');

/*
|--------------------------------------------------------------------------
| Data types
|--------------------------------------------------------------------------
|
| One entry per data type, keyed by the code stored in surveys.type (and
| survey_types.code). Read through helpers/data_type_helper.php; do not
| hard-code type lists or aliases elsewhere.
|
|   aliases       other names accepted as input (URLs, API, settings). Lowercase.
|   facets_key    filter list setting: configurations.facets_<facets_key>
|   schema        JSON schema: application/schemas/<schema>-schema.json
|   template_key  key for display, editor and deposit templates
|   model         dataset model: Dataset_<model>_model
|
| Labels come from language files, so they are translated:
|   singular      study_type_<code>   (catalog_admin_lang)
|   plural        tab_<code>          (catalog_search_lang, the catalog tab)
|
| Order is the default display order.
|
*/
$config['data_types'] = array(
	'survey' => array(
		'aliases'      => array('microdata', 'surveys'),
		'facets_key'   => 'microdata',
		'schema'       => 'survey',
		'template_key' => 'survey',
		'model'        => 'microdata',
	),
	'timeseries' => array(
		'aliases'      => array('indicator', 'indicators'),
		'facets_key'   => 'timeseries',
		'schema'       => 'timeseries',
		'template_key' => 'timeseries',
		'model'        => 'timeseries',
	),
	'timeseriesdb' => array(
		// "Dataset" is the product name for an indicator database.
		'aliases'      => array('dataset', 'datasets', 'timeseries-db', 'timeseries_db', 'indicator-db', 'indicator_db'),
		'facets_key'   => 'timeseriesdb',
		'schema'       => 'timeseries-db',
		'template_key' => 'timeseries-db',
		'model'        => 'timeseriesdb',
	),
	'geospatial' => array(
		'aliases'      => array(),
		'facets_key'   => 'geospatial',
		'schema'       => 'geospatial',
		'template_key' => 'geospatial',
		'model'        => 'geospatial',
	),
	'document' => array(
		'aliases'      => array('documents'),
		'facets_key'   => 'document',
		'schema'       => 'document',
		'template_key' => 'document',
		'model'        => 'document',
	),
	'table' => array(
		'aliases'      => array('tables'),
		'facets_key'   => 'table',
		'schema'       => 'table',
		'template_key' => 'table',
		'model'        => 'table',
	),
	'image' => array(
		'aliases'      => array('images', 'photo'),
		'facets_key'   => 'image',
		'schema'       => 'image',
		'template_key' => 'image',
		'model'        => 'image',
	),
	'video' => array(
		'aliases'      => array('videos'),
		'facets_key'   => 'video',
		'schema'       => 'video',
		'template_key' => 'video',
		'model'        => 'video',
	),
	'script' => array(
		'aliases'      => array('scripts'),
		'facets_key'   => 'script',
		'schema'       => 'script',
		'template_key' => 'script',
		'model'        => 'script',
	),
);
