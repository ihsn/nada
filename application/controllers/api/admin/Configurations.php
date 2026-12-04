<?php

require(APPPATH.'/libraries/MY_REST_Controller.php');

/**
 * Admin site configurations API.
 *
 * Base URL: /api/admin/configurations
 *
 * Standard verbs:
 *   GET    — list all settings or one key (optional last URI segment)
 *   PUT    — create/update one or many keys (JSON body)
 *   PATCH  — same as PUT (partial updates: only keys sent are written)
 *   DELETE — remove one key (requires key in URI or JSON body for POST alias)
 *
 * POST aliases (when PUT/DELETE are blocked):
 *   POST .../save           — same as PUT index (batch)
 *   POST .../save/{key}     — same as PUT with single key
 *   POST .../patch          — same as PATCH index
 *   POST .../patch/{key}    — same as PATCH with single key
 *   POST .../remove         — body: {"key":"name"} when key not in URI
 *   POST .../remove/{key}   — same as DELETE for one key
 *
 * Catalog type tabs (survey_types.weight):
 *   GET  .../dataset_types
 *   POST .../dataset_types_reorder  — body: {"codes":["survey",...]}
 */
class Configurations extends MY_REST_Controller
{
	/** Keys stored as JSON in DB (Site_configurations). */
	protected $json_value_keys = array('admin_allowed_ip', 'admin_allowed_hosts', 'supported_languages', 'legacy_study_templates');

	/** Never expose raw values for these keys on GET. */
	protected $secret_keys = array(
		'smtp_pass',
		'sendgrid_api_key',
		'microsoft_graph_client_secret',
		'nada_ai_api_key',
		'acs_access_key',
		'acs_connection_string',
	);

	public function __construct()
	{
		parent::__construct();
		$this->load->model('Configurations_model');
		$this->load->library('acl_manager');
		$this->is_authenticated_or_die();
	}

	protected function require_configurations_edit()
	{
		$this->has_access('configurations', 'edit');
	}

	/**
	 * GET /api/admin/configurations
	 * GET /api/admin/configurations/{key}
	 *
	 * Query: keys=key1,key2 (ignored when {key} is present)
	 */
	public function index_get($key = null)
	{
		try
		{
			$this->require_configurations_edit();

			$config = $this->Configurations_model->get_config_array();

			if ($key !== null && $key !== '')
			{
				if (!isset($config[$key]))
				{
					$this->set_response(
						array('status' => 'error', 'message' => 'NOT_FOUND'),
						REST_Controller::HTTP_NOT_FOUND
					);
					return;
				}

				$one = array($key => $config[$key]);
				$one = $this->mask_secrets($one);
				$one = $this->decode_json_values_for_output($one);

				$this->set_response(
					array(
						'status' => 'success',
						'key'    => $key,
						'value'  => isset($one[$key]) ? $one[$key] : null,
					),
					REST_Controller::HTTP_OK
				);
				return;
			}

			$keys_filter = $this->input->get('keys');
			if (is_string($keys_filter) && $keys_filter !== '')
			{
				$want = array_filter(array_map('trim', explode(',', $keys_filter)));
				$config = array_intersect_key($config, array_flip($want));
			}

			$config = $this->mask_secrets($config);
			$config = $this->decode_json_values_for_output($config);

			$this->set_response(
				array(
					'status'   => 'success',
					'settings' => $config,
				),
				REST_Controller::HTTP_OK
			);
		}
		catch (AclAccessDeniedException $e)
		{
			$this->set_response(array('status' => 'error', 'message' => 'ACCESS_DENIED'), REST_Controller::HTTP_FORBIDDEN);
		}
		catch (Exception $e)
		{
			$this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
		}
	}

	/**
	 * GET /api/admin/configurations/meta
	 *
	 * UI-only fields (language folders, ISO list, path checks) not stored as single keys.
	 */
	public function meta_get()
	{
		try
		{
			$this->require_configurations_edit();

			$this->load->library('translator');
			$this->lang->load('configurations');

			$c               = $this->Configurations_model->get_config_array();
			$catalog_root    = isset($c['catalog_root']) ? $c['catalog_root'] : '';
			$ddi_import      = isset($c['ddi_import_folder']) ? $c['ddi_import_folder'] : '';
			$lang_codes      = $this->config->item('language_codes');

			if (!is_array($lang_codes))
			{
				$lang_codes = array();
			}

			$this->config->load('iso_languages');
			$iso_languages = $this->config->item('iso_languages');
			if (!is_array($iso_languages))
			{
				$iso_languages = array();
			}

			$this->load->helper('display_template');
			$catalog_study_types = array();
			foreach (display_template_catalog_study_types() as $type) {
				$catalog_study_types[] = array(
					'value' => $type,
					'title' => t('legacy_study_type_' . str_replace('-', '_', $type)),
				);
			}

			$this->load->model('Survey_type_model');
			$dataset_types = $this->Survey_type_model->get_types_for_ordering();

			$meta = array(
				'available_folders'         => $this->translator->get_languages_array(),
				'language_codes'            => $lang_codes,
				'iso_languages'             => $iso_languages,
				'email_config_file_exists'  => file_exists(APPPATH.'config/email.php'),
				'paths_ok'                  => array(
					'catalog_root'       => ($catalog_root !== '' && is_dir($catalog_root)),
					'ddi_import_folder'  => ($ddi_import !== '' && is_dir($ddi_import)),
				),
				'catalog_study_types'       => $catalog_study_types,
				'dataset_types'             => $dataset_types,
				'datadeposit'               => $this->datadeposit_meta(),
				'secrets_set'               => $this->secrets_set($c),
			);

			$this->set_response(
				array(
					'status' => 'success',
					'meta'   => $meta,
				),
				REST_Controller::HTTP_OK
			);
		}
		catch (AclAccessDeniedException $e)
		{
			$this->set_response(array('status' => 'error', 'message' => 'ACCESS_DENIED'), REST_Controller::HTTP_FORBIDDEN);
		}
		catch (Exception $e)
		{
			$this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
		}
	}

	/**
	 * GET /api/admin/configurations/dataset_types
	 *
	 * Catalog search type-tab order (survey_types by weight DESC).
	 */
	public function dataset_types_get()
	{
		try
		{
			$this->require_configurations_edit();
			$this->load->model('Survey_type_model');
			$this->set_response(
				array(
					'status' => 'success',
					'types'  => $this->Survey_type_model->get_types_for_ordering(),
				),
				REST_Controller::HTTP_OK
			);
		}
		catch (AclAccessDeniedException $e)
		{
			$this->set_response(array('status' => 'error', 'message' => 'ACCESS_DENIED'), REST_Controller::HTTP_FORBIDDEN);
		}
		catch (Exception $e)
		{
			$this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
		}
	}

	/**
	 * POST /api/admin/configurations/dataset_types_reorder
	 *
	 * Body: { "codes": ["survey", "geospatial", ...] } — first code becomes the leftmost tab.
	 */
	public function dataset_types_reorder_post()
	{
		try
		{
			$this->require_configurations_edit();
			$this->load->model('Survey_type_model');

			$payload = $this->read_json_body_optional();

			$codes = array();
			if (isset($payload['codes']) && is_array($payload['codes'])) {
				$codes = $payload['codes'];
			} elseif ($payload && array_keys($payload) === range(0, count($payload) - 1)) {
				$codes = $payload;
			}

			$types = $this->Survey_type_model->reorder_by_codes($codes);
			$this->set_response(
				array(
					'status' => 'success',
					'types'  => $types,
				),
				REST_Controller::HTTP_OK
			);
		}
		catch (AclAccessDeniedException $e)
		{
			$this->set_response(array('status' => 'error', 'message' => 'ACCESS_DENIED'), REST_Controller::HTTP_FORBIDDEN);
		}
		catch (Exception $e)
		{
			$this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
		}
	}

	/**
	 * PUT /api/admin/configurations
	 * PUT /api/admin/configurations/{key}
	 */
	public function index_put($key = null)
	{
			$this->_save_from_request($key);
	}

	/**
	 * PATCH /api/admin/configurations
	 * PATCH /api/admin/configurations/{key}
	 */
	public function index_patch($key = null)
	{
			$this->_save_from_request($key);
	}

	/**
	 * DELETE /api/admin/configurations/{key}
	 */
	public function index_delete($key = null)
	{
		try
		{
			$this->require_configurations_edit();

			if ($key === null || $key === '')
			{
				$this->set_response(
					array('status' => 'error', 'message' => 'KEY_REQUIRED'),
					REST_Controller::HTTP_BAD_REQUEST
				);
				return;
			}

			$this->Configurations_model->delete_by_name($key);

			$this->set_response(
				array('status' => 'success', 'key' => $key),
				REST_Controller::HTTP_OK
			);
		}
		catch (AclAccessDeniedException $e)
		{
			$this->set_response(array('status' => 'error', 'message' => 'ACCESS_DENIED'), REST_Controller::HTTP_FORBIDDEN);
		}
		catch (Exception $e)
		{
			$this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
		}
	}

	/** POST alias for PUT (batch or single when path includes save/{key}). */
	public function save_post($key = null)
	{
		return $this->index_put($key);
	}

	/** POST alias for PATCH. */
	public function patch_post($key = null)
	{
		return $this->index_patch($key);
	}

	/**
	 * POST alias for DELETE.
	 * POST body may contain {"key":"..."} when key is not in the path.
	 */
	public function remove_post($key = null)
	{
		if ($key === null || $key === '')
		{
			try
			{
				$body = $this->read_json_body_optional();
				if (isset($body['key']))
				{
					$key = $body['key'];
				}
				elseif (isset($body['name']))
				{
					$key = $body['name'];
				}
			}
			catch (Exception $e)
			{
				//
			}
		}

		return $this->index_delete($key);
	}

	protected function _save_from_request($uri_key = null)
	{
		try
		{
			$this->require_configurations_edit();

			$payload = $this->read_json_body_mixed();
			if ($uri_key !== null && $uri_key !== '' && $payload === null)
			{
				$payload = '';
			}

			if (($uri_key === null || $uri_key === '')
				&& ($payload === null || ($payload === array() && $this->body_stream_empty())))
			{
				$this->set_response(
					array('status' => 'error', 'message' => 'EMPTY_PAYLOAD'),
					REST_Controller::HTTP_BAD_REQUEST
				);
				return;
			}

			if (($uri_key === null || $uri_key === '') && $payload !== null && !is_array($payload))
			{
				throw new Exception('INVALID_PAYLOAD_BATCH');
			}

			$options = $this->normalize_save_payload($uri_key, $payload);

			if (count($options) === 0)
			{
				$this->set_response(
					array('status' => 'error', 'message' => 'EMPTY_PAYLOAD'),
					REST_Controller::HTTP_BAD_REQUEST
				);
				return;
			}

			$this->apply_save_validation($options);

			if (!$this->Configurations_model->update($options))
			{
				$this->set_response(
					array('status' => 'error', 'message' => 'SAVE_FAILED'),
					REST_Controller::HTTP_INTERNAL_SERVER_ERROR
				);
				return;
			}

			$saved = $this->Configurations_model->get_config_array();
			$saved = array_intersect_key($saved, $options);
			$saved = $this->mask_secrets($saved);
			$saved = $this->decode_json_values_for_output($saved);

			$this->set_response(
				array(
					'status'        => 'success',
					'saved_keys'    => array_keys($options),
					'saved_settings'=> $saved,
				),
				REST_Controller::HTTP_OK
			);
		}
		catch (AclAccessDeniedException $e)
		{
			$this->set_response(array('status' => 'error', 'message' => 'ACCESS_DENIED'), REST_Controller::HTTP_FORBIDDEN);
		}
		catch (Exception $e)
		{
			$this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
		}
	}

	/**
	 * Build flat key => value for model from URI + decoded JSON body.
	 *
	 * @param string|null $uri_key
	 * @param mixed       $payload  Scalar or array from json_decode(..., true)
	 */
	protected function normalize_save_payload($uri_key, $payload)
	{
		$flat = array();

		if ($uri_key !== null && $uri_key !== '')
		{
			$val = $payload;

			if (is_array($payload))
			{
				if (array_key_exists('value', $payload))
				{
					$val = $payload['value'];
				}
				elseif ($this->is_assoc($payload) && count($payload) === 1)
				{
					$only_key = key($payload);
					if (!in_array($only_key, array('settings', 'values'), TRUE))
					{
						$val = reset($payload);
					}
				}
			}

			$flat[$uri_key] = $val;
		}
		else
		{
			if (!is_array($payload))
			{
				return array();
			}

			if (isset($payload['settings']) && is_array($payload['settings']))
			{
				$flat = $payload['settings'];
			}
			elseif (isset($payload['values']) && is_array($payload['values']))
			{
				$flat = $payload['values'];
			}
			else
			{
				$flat = $payload;
				unset($flat['settings'], $flat['values']);
			}
		}

		return $this->encode_values_for_storage($flat);
	}

	protected function encode_values_for_storage(array $flat)
	{
		$out = array();

		foreach ($flat as $name => $value)
		{
			if (!is_string($name) || $name === '')
			{
				continue;
			}

			if ($this->is_secret_key($name) && ($value === '' || $value === null))
			{
				continue;
			}

			if (in_array($name, $this->json_value_keys, TRUE))
			{
				if (is_array($value))
				{
					$out[$name] = json_encode($value);
				}
				elseif (is_string($value))
				{
					json_decode($value, TRUE);
					if (json_last_error() === JSON_ERROR_NONE)
					{
						$out[$name] = $value;
					}
					else
					{
						$out[$name] = json_encode($value);
					}
				}
				else
				{
					$out[$name] = json_encode($value);
				}
				continue;
			}

			if (is_array($value) || is_object($value))
			{
				$out[$name] = json_encode($value);
			}
			else
			{
				$out[$name] = (string) $value;
			}
		}

		return $out;
	}

	protected function apply_save_validation(array &$options)
	{
		foreach ($options as $key => &$value)
		{
			if ($key === 'language')
			{
				if (!$this->language_folder_exists((string) $value))
				{
					unset($options[$key]);
				}
				continue;
			}

			if (!$this->is_secret_key($key) && is_string($value))
			{
				$value = $this->security->xss_clean($value);
			}

			if ($key === 'legacy_study_templates')
			{
				$this->load->helper('display_template');
				$decoded = is_string($value) ? json_decode($value, true) : $value;
				$clean = display_template_normalize_legacy_study_types($decoded);
				$value = json_encode($clean);
				continue;
			}

			if ($key === 'admin_header_background')
			{
				$value = strtoupper(trim((string) $value));
				if ($value === '')
				{
					continue;
				}
				if (preg_match('/^#[0-9A-F]{8}$/', $value))
				{
					// Normalize #RRGGBBAA to #RRGGBB for consistent storage/rendering.
					$value = substr($value, 0, 7);
				}
				if (!preg_match('/^#[0-9A-F]{6}$/', $value))
				{
					throw new Exception('INVALID_COLOR:admin_header_background');
				}
			}

			if (in_array($key, array('catalog_root', 'ddi_import_folder'), TRUE))
			{
				if ($value !== '' && !is_dir((string) $value))
				{
					throw new Exception('INVALID_FOLDER:'.$key);
				}
			}

			if ($key === 'data_classifications_enabled')
			{
				$v = strtolower(trim((string) $value));
				if (! in_array($v, array('yes', 'no'), true))
				{
					throw new Exception('INVALID_VALUE:data_classifications_enabled');
				}
				$value = $v;
			}

			if (in_array($key, array('site_user_register', 'site_password_protect', 'site_notice_enabled', 'site_notice_bar_enabled'), TRUE))
			{
				$v = strtolower(trim((string) $value));
				if (! in_array($v, array('yes', 'no'), true))
				{
					throw new Exception('INVALID_VALUE:'.$key);
				}
				$value = $v;
			}

			if (in_array($key, array('site_notice_title', 'site_notice_message', 'site_notice_bar_text'), TRUE))
			{
				$value = trim((string) $value);
				$max_length = $key === 'site_notice_message' ? 4000 : 255;
				if (mb_strlen($value, 'UTF-8') > $max_length)
				{
					throw new Exception('INVALID_LENGTH:'.$key);
				}
			}

			if ($key === 'site_notice_remember_minutes')
			{
				$v = trim((string) $value);
				if (! ctype_digit($v))
				{
					throw new Exception('INVALID_VALUE:site_notice_remember_minutes');
				}
				$value = (string) (int) $v;
			}

			if ($key === 'nada_ai_url')
			{
				$value = rtrim(trim((string) $value), '/');
				if ($value !== '')
				{
					$scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
					if (filter_var($value, FILTER_VALIDATE_URL) === FALSE || !in_array($scheme, array('http', 'https'), TRUE))
					{
						throw new Exception('INVALID_URL:nada_ai_url');
					}
				}
			}

			if ($key === 'nada_ai_on_outage')
			{
				$v = strtolower(trim((string) $value));
				if (! in_array($v, array('database', 'error'), true))
				{
					throw new Exception('INVALID_VALUE:nada_ai_on_outage');
				}
				$value = $v;
			}

			if ($key === 'nada_ai_multilingual')
			{
				$v = strtolower(trim((string) $value));
				if (! in_array($v, array('yes', 'no'), true))
				{
					throw new Exception('INVALID_VALUE:nada_ai_multilingual');
				}
				$value = $v;
			}

			if ($key === 'nada_ai_debug')
			{
				$v = strtolower(trim((string) $value));
				if (in_array($v, array('1', 'true', 'yes', 'on'), true))
				{
					$value = 'true';
				}
				elseif (in_array($v, array('0', 'false', 'no', 'off', ''), true))
				{
					$value = 'false';
				}
				else
				{
					throw new Exception('INVALID_VALUE:nada_ai_debug');
				}
			}

			if ($key === 'tables_api_cache_enabled')
			{
				$v = strtolower(trim((string) $value));
				if (! in_array($v, array('yes', 'no'), true))
				{
					throw new Exception('INVALID_VALUE:tables_api_cache_enabled');
				}
				$value = $v;
			}

			if (in_array($key, array('tables_api_cache_min_limit', 'tables_api_cache_max_entries'), TRUE))
			{
				// min_limit: the data API caps limit at 10000; max_entries: files kept per table
				$range = $key === 'tables_api_cache_min_limit' ? array(1, 10000) : array(100, 100000);
				$v = trim((string) $value);
				if (! ctype_digit($v) || (int) $v < $range[0] || (int) $v > $range[1])
				{
					throw new Exception('INVALID_VALUE:'.$key);
				}
				$value = (string) (int) $v;
			}

			if ($key === 'deposit_max_upload_size')
			{
				$mb = (int) $value;
				if ($mb < 1 || $mb > 16384)
				{
					throw new Exception('INVALID_VALUE:deposit_max_upload_size');
				}
				$value = (string) $mb;
			}
		}
		unset($value);

		$this->validate_search_engine($options);
	}

	/**
	 * search_engine and search_index_engine must be known engines; search_engine is database or the index engine (an
	 * engine whose index is not kept in sync cannot serve searches); nada-ai needs an API URL.
	 *
	 * Section saves send only their own keys, so each value is resolved from the payload first and the stored value
	 * second.
	 *
	 * @param array $options key => value about to be stored (already normalised)
	 */
	protected function validate_search_engine(array &$options)
	{
		$keys = array('search_engine', 'search_index_engine', 'nada_ai_url');
		if (count(array_intersect($keys, array_keys($options))) === 0)
		{
			return;
		}

		$stored = $this->Configurations_model->get_config_array();
		$value = function ($key, $default) use ($options, $stored) {
			if (array_key_exists($key, $options)) {
				return (string) $options[$key];
			}
			return isset($stored[$key]) ? (string) $stored[$key] : $default;
		};

		$engine = strtolower(trim($value('search_engine', 'database')));
		if (!in_array($engine, array('database', 'solr', 'nada_ai'), TRUE))
		{
			throw new Exception('INVALID_VALUE:search_engine');
		}

		$index_engine = strtolower(trim($value('search_index_engine', 'none')));
		if (!in_array($index_engine, array('none', 'solr', 'nada_ai'), TRUE))
		{
			throw new Exception('INVALID_VALUE:search_index_engine');
		}

		if ($engine !== 'database' && $engine !== $index_engine)
		{
			throw new Exception('SEARCH_ENGINE_NOT_INDEXED');
		}

		if (array_key_exists('search_engine', $options))
		{
			$options['search_engine'] = $engine;
		}
		if (array_key_exists('search_index_engine', $options))
		{
			$options['search_index_engine'] = $index_engine;
		}

		if (($engine === 'nada_ai' || $index_engine === 'nada_ai') && trim($value('nada_ai_url', '')) === '')
		{
			throw new Exception('NADA_AI_URL_REQUIRED');
		}
	}

	protected function datadeposit_meta()
	{
		$this->load->helper('datadeposit');
		return array(
			'enabled' => datadeposit_is_enabled(),
			'allowed_resource_types' => datadeposit_allowed_resource_types(),
			'enable_config_file' => 'application/config/datadeposit.php',
		);
	}

	protected function language_folder_exists($folder)
	{
		if ($folder === '' || !is_string($folder))
		{
			return FALSE;
		}

		if (file_exists(APPPATH.'language/'.$folder))
		{
			return TRUE;
		}

		$userdata = $this->config->item('userdata_path');
		if (!empty($userdata) && is_dir($userdata.'/language/'.$folder))
		{
			return TRUE;
		}

		return FALSE;
	}

	protected function mask_secrets(array $config)
	{
		foreach ($this->secret_keys as $sk)
		{
			if (array_key_exists($sk, $config))
			{
				$config[$sk] = '';
			}
		}

		return $config;
	}

	/**
	 * Which secret keys currently hold a value. GET masks the values themselves, so the
	 * UI uses this to show that one is saved.
	 *
	 * @param array $config raw key => value rows from the configurations table
	 * @return array<string, bool>
	 */
	protected function secrets_set(array $config)
	{
		$set = array();
		foreach ($this->secret_keys as $sk)
		{
			$set[$sk] = isset($config[$sk]) && (string) $config[$sk] !== '';
		}

		return $set;
	}

	protected function decode_json_values_for_output(array $config)
	{
		foreach ($this->json_value_keys as $jk)
		{
			if (!isset($config[$jk]) || !is_string($config[$jk]))
			{
				continue;
			}

			$decoded = json_decode($config[$jk], TRUE);
			if (json_last_error() === JSON_ERROR_NONE)
			{
				$config[$jk] = $decoded;
			}
		}

		return $config;
	}

	protected function is_secret_key($name)
	{
		return in_array($name, $this->secret_keys, TRUE);
	}

	protected function is_assoc(array $arr)
	{
		return array_keys($arr) !== range(0, count($arr) - 1);
	}

	/**
	 * JSON body as associative array (for POST delete body).
	 */
	protected function read_json_body_optional()
	{
		$raw = $this->input->raw_input_stream;
		if ($raw === null || trim($raw) === '')
		{
			return array();
		}

		$data = json_decode($raw, TRUE);
		if (json_last_error() !== JSON_ERROR_NONE)
		{
			throw new Exception('INVALID_JSON_INPUT');
		}

		return is_array($data) ? $data : array();
	}

	/**
	 * Decoded JSON body for writes; null if stream empty.
	 *
	 * @return mixed|null
	 */
	protected function read_json_body_mixed()
	{
		if ($this->body_stream_empty())
		{
			return NULL;
		}

		$raw = $this->input->raw_input_stream;
		$data = json_decode($raw, TRUE);
		if (json_last_error() !== JSON_ERROR_NONE)
		{
			throw new Exception('INVALID_JSON_INPUT');
		}

		return $data;
	}

	protected function body_stream_empty()
	{
		$raw = $this->input->raw_input_stream;

		return $raw === null || trim($raw) === '';
	}

	/**
	 * GET /api/admin/configurations/test_email
	 *
	 * Form defaults from application/config/email.php (password never returned).
	 */
	public function test_email_get()
	{
		try
		{
			$this->require_configurations_edit();
			$this->config->load('email', FALSE, TRUE); // email.php is optional: blank defaults without it

			$auth = $this->config->item('smtp_auth');
			$crypto = $this->config->item('smtp_crypto');
			if (!is_string($crypto))
			{
				$crypto = '';
			}

			$this->set_response(
				array(
					'status' => 'success',
					'form'   => array(
						'smtp_host'   => (string) $this->config->item('smtp_host'),
						'smtp_port'   => (string) $this->config->item('smtp_port'),
						'smtp_user'   => (string) $this->config->item('smtp_user'),
						'smtp_auth'   => ($auth === TRUE || $auth === 'true' || $auth === '1' || $auth === 1),
						'smtp_crypto' => $crypto,
						'useragent'   => (string) ($this->config->item('useragent') ? $this->config->item('useragent') : 'CodeIgniter'),
						'mail_from'   => (string) ($this->config->item('smtp_email') ?: $this->config->item('smtp_user')),
						'smtp_pass'   => '',
					),
				),
				REST_Controller::HTTP_OK
			);
		}
		catch (AclAccessDeniedException $e)
		{
			$this->set_response(array('status' => 'error', 'message' => 'ACCESS_DENIED'), REST_Controller::HTTP_FORBIDDEN);
		}
		catch (Exception $e)
		{
			$this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
		}
	}

	/**
	 * POST /api/admin/configurations/test_email_send
	 *
	 * JSON body mirrors legacy send_test_email POST fields.
	 */
	public function test_email_send_post()
	{
		try
		{
			$this->require_configurations_edit();
			$this->load->helper('email');
			$this->load->library('email');

			$body = $this->read_json_body_optional();

			$mail_to = isset($body['mail_to']) ? trim((string) $body['mail_to']) : '';
			if ($mail_to === '' || ! valid_email($mail_to))
			{
				$this->set_response(
					array('status' => 'error', 'message' => 'INVALID_MAIL_TO'),
					REST_Controller::HTTP_BAD_REQUEST
				);
				return;
			}

			$this->config->load('email', FALSE, TRUE); // email.php is optional: blank defaults without it

			$smtp_pass = isset($body['smtp_pass']) ? (string) $body['smtp_pass'] : '';
			if ($smtp_pass === '')
			{
				$smtp_pass = (string) $this->config->item('smtp_pass');
			}

			$smtp_auth_raw = isset($body['smtp_auth']) ? $body['smtp_auth'] : FALSE;
			$smtp_auth     = ($smtp_auth_raw === TRUE || $smtp_auth_raw === 'true' || $smtp_auth_raw === '1' || $smtp_auth_raw === 1);

			$smtp_crypto = isset($body['smtp_crypto']) ? (string) $body['smtp_crypto'] : '';
			if ($smtp_crypto !== '' && $smtp_crypto !== 'tls' && $smtp_crypto !== 'ssl')
			{
				$smtp_crypto = '';
			}

			$config = array(
				'protocol'    => 'smtp',
				'useragent'   => isset($body['useragent']) ? (string) $body['useragent'] : 'CodeIgniter',
				'smtp_host'   => isset($body['smtp_host']) ? (string) $body['smtp_host'] : '',
				'smtp_port'   => isset($body['smtp_port']) ? (string) $body['smtp_port'] : '25',
				'smtp_user'   => isset($body['smtp_user']) ? (string) $body['smtp_user'] : '',
				'smtp_pass'   => $smtp_pass,
				'mailtype'    => 'html',
				'smtp_debug'  => 2,
				'smtp_auth'   => $smtp_auth,
				'smtp_crypto' => $smtp_crypto,
			);

			$this->email->initialize($config);

			$mail_from = isset($body['mail_from']) ? trim((string) $body['mail_from']) : '';
			if ($mail_from !== '')
			{
				$this->email->from($mail_from);
			}

			$this->email->to($mail_to);
			$this->email->subject('NADA test email');
			$this->email->message('NADA test email message body');

			$ok       = $this->email->send();
			$debugger = $this->email->print_debugger(array('headers', 'subject', 'body'));
			if (! is_string($debugger))
			{
				$debugger = '';
			}

			$this->set_response(
				array(
					'status'   => 'success',
					'sent'     => (bool) $ok,
					'debugger' => $debugger,
				),
				REST_Controller::HTTP_OK
			);
		}
		catch (AclAccessDeniedException $e)
		{
			$this->set_response(array('status' => 'error', 'message' => 'ACCESS_DENIED'), REST_Controller::HTTP_FORBIDDEN);
		}
		catch (Exception $e)
		{
			$this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
		}
	}
}
