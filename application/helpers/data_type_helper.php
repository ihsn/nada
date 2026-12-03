<?php defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Data type codes, aliases and labels, from config/data_types.php.
 *
 * The code is what surveys.type stores (survey, timeseries, timeseriesdb, ...).
 * Aliases (microdata, indicator, indicator-db, timeseries-db, ...) are accepted as
 * input and turned into the code with data_type_code().
 */

if (!function_exists('data_types')) {
	/**
	 * @return array<string, array> code => entry
	 */
	function data_types()
	{
		static $types = null;
		if ($types === null) {
			$CI =& get_instance();
			$CI->config->load('data_types', true);
			$types = (array) $CI->config->item('data_types', 'data_types');
		}
		return $types;
	}
}

if (!function_exists('data_type_codes')) {
	/**
	 * @return string[] Stored codes, in display order
	 */
	function data_type_codes()
	{
		return array_keys(data_types());
	}
}

if (!function_exists('data_type_code')) {
	/**
	 * The stored code for a code or alias, or null when it is not a data type.
	 *
	 * @param mixed $value
	 * @return string|null
	 */
	function data_type_code($value)
	{
		static $lookup = null;
		if ($lookup === null) {
			$lookup = array();
			foreach (data_types() as $code => $entry) {
				$lookup[$code] = $code;
				foreach ($entry['aliases'] as $alias) {
					$lookup[$alias] = $code;
				}
			}
		}
		if (!is_scalar($value)) {
			return null;
		}
		$key = strtolower(trim((string) $value));
		return isset($lookup[$key]) ? $lookup[$key] : null;
	}
}

if (!function_exists('data_type_property')) {
	/**
	 * One property of a type's entry (facets_key, schema, template_key, model).
	 *
	 * @param string $value Code or alias
	 * @param string $property
	 * @return string|null Null when the type is unknown
	 */
	function data_type_property($value, $property)
	{
		$code = data_type_code($value);
		if ($code === null) {
			return null;
		}
		$types = data_types();
		return isset($types[$code][$property]) ? $types[$code][$property] : null;
	}
}

if (!function_exists('data_type_facets_key')) {
	/**
	 * Key of the filter list setting: configurations.facets_<key>.
	 */
	function data_type_facets_key($value)
	{
		return data_type_property($value, 'facets_key');
	}
}

if (!function_exists('data_type_schema')) {
	/**
	 * Schema name: application/schemas/<name>-schema.json.
	 */
	function data_type_schema($value)
	{
		return data_type_property($value, 'schema');
	}
}

if (!function_exists('data_type_template_key')) {
	/**
	 * Key used by display, editor and deposit templates.
	 */
	function data_type_template_key($value)
	{
		return data_type_property($value, 'template_key');
	}
}

if (!function_exists('data_type_label')) {
	/**
	 * Display name, as the public catalog shows it: "Microdata", "Indicator", "Dataset"
	 * (plural: the catalog tab, "Indicators", "Datasets").
	 *
	 * @param string $value Code or alias
	 * @param bool $plural
	 * @return string
	 */
	function data_type_label($value, $plural = false)
	{
		static $loaded = false;
		$CI =& get_instance();
		if (!$loaded) {
			$CI->lang->load('catalog_admin');
			$CI->lang->load('catalog_search');
			$loaded = true;
		}

		$code = data_type_code($value);
		if ($code === null) {
			return ucwords(str_replace(array('_', '-'), ' ', (string) $value));
		}
		$line = $CI->lang->line(($plural ? 'tab_' : 'study_type_') . $code);
		return $line ? $line : ucfirst($code);
	}
}

if (!function_exists('data_type_labels')) {
	/**
	 * @param bool $plural
	 * @return array<string, string> code => label
	 */
	function data_type_labels($plural = false)
	{
		$labels = array();
		foreach (data_type_codes() as $code) {
			$labels[$code] = data_type_label($code, $plural);
		}
		return $labels;
	}
}
