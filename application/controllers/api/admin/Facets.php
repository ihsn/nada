<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require(APPPATH.'/libraries/MY_REST_Controller.php');

/**
 * Admin facets API.
 *
 * Base URL: /api/admin/facets
 * Auth: session or API key; ACL facets/* per endpoint.
 */
class Facets extends MY_REST_Controller
{
	public function __construct()
	{
        parent::__construct();
        $this->load->model("Facet_model");
		$this->is_authenticated_or_die();
    }


    // GET /api/admin/facets — all facets (system first, then custom) with term counts and the
    // catalog tabs each one is shown on (after inheritance; none when disabled)
    public function index_get()
    {
        $this->require_access('facets', 'view');

        try {
            $rows  = $this->Facet_model->select_terms_counts_detailed();
            $lists = $this->Facet_model->resolved_tab_lists();

            $facets = array();
            foreach ((array) $rows as $row) {
                $row['enabled'] = (int) $row['enabled'];
                $row['total']   = (int) $row['total'];
                $row['tabs']    = array();
                foreach ($lists as $key => $names) {
                    if (in_array($row['name'], $names, true)) {
                        $row['tabs'][] = $key;
                    }
                }
                $facets[] = $row;
            }
            usort($facets, function ($a, $b) {
                $ac = $a['facet_type'] === 'core' ? 0 : 1;
                $bc = $b['facet_type'] === 'core' ? 0 : 1;
                return $ac === $bc ? strcasecmp((string) $a['title'], (string) $b['title']) : $ac - $bc;
            });
            $this->set_response(array('status' => 'success', 'facets' => $facets), REST_Controller::HTTP_OK);
        } catch (Exception $e) {
            $this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
        }
    }


    // GET /api/admin/facets/get/{name} — single facet by name (with decoded mappings)
    public function get_get($name = null)
    {
        $this->require_access('facets', 'view');

        try {
            $facet = $this->Facet_model->get_facet_by_name($name);
            if (!$facet) {
                $this->set_response(array('status' => 'error', 'message' => 'Facet not found'), REST_Controller::HTTP_NOT_FOUND);
                return;
            }
            if (isset($facet['mappings'])) {
                $facet['mappings'] = json_decode($facet['mappings'], true) ?: array();
            }
            $this->set_response(array('status' => 'success', 'facet' => $facet), REST_Controller::HTTP_OK);
        } catch (Exception $e) {
            $this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
        }
    }


    // GET /api/admin/facets/terms/{id} — terms for a given facet
    public function terms_get($id = null)
    {
        $this->require_access('facets', 'view');

        try {
            $facet = $this->Facet_model->select_single($id);
            $terms = $this->Facet_model->get_facet_terms($id);
            $this->set_response(array(
                'status' => 'success',
                'facet'  => $facet,
                'terms'  => array_values((array) $terms),
            ), REST_Controller::HTTP_OK);
        } catch (Exception $e) {
            $this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
        }
    }


    // GET /api/admin/facets/ordering — current per-type ordering + full facets map
    public function ordering_get()
    {
        $this->require_access('facets', 'view');

        try {
            // ordering: each type's stored list; null when the type has no setting (it uses the
            // All list; for All itself, every enabled facet).
            $ordering = $this->Facet_model->tab_settings();
            $facets   = array();
            foreach ($this->Facet_model->select_all() as $name => $row) {
                $facets[$name] = array(
                    'name'       => $row['name'],
                    'title'      => $row['title'],
                    'facet_type' => $row['facet_type'],
                    'enabled'    => (int) $row['enabled'],
                );
            }
            $this->set_response(array('status' => 'success', 'ordering' => $ordering, 'facets' => $facets), REST_Controller::HTTP_OK);
        } catch (Exception $e) {
            $this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
        }
    }


    // GET /api/admin/facets/stats — indexer stats (term value counts + studies total)
    public function stats_get()
    {
        $this->require_access('facets', 'view');

        try {
            $this->load->model('Dataset_model');
            $rows   = $this->Facet_model->select_term_value_counts('user');
            $count  = $this->Dataset_model->get_total_count();
            $this->set_response(array(
                'status'        => 'success',
                'stats'         => array_values((array) $rows),
                'studies_count' => $count,
            ), REST_Controller::HTTP_OK);
        } catch (Exception $e) {
            $this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
        }
    }


    // POST /api/admin/facets/delete/{id} — delete a user facet
    public function delete_post($id = null)
    {
        $this->require_access('facets', 'delete');

        try {
            $facet = $this->Facet_model->select_single($id);
            if ($facet && $facet['facet_type'] === 'core') {
                $this->set_response(array('status' => 'error', 'message' => 'Core facets cannot be deleted'), REST_Controller::HTTP_BAD_REQUEST);
                return;
            }
            $this->Facet_model->delete_facet($id);
            $this->set_response(array('status' => 'success'), REST_Controller::HTTP_OK);
        } catch (Exception $e) {
            $this->set_response(array('status' => 'error', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
        }
    }


    


    /**
	 *
	 * recursive function to reindex all facets
	 *
	 * @start_row start importing from a row number or NULL to start from first id
	 * @limit number of records to read at a time
	 * @loop whether to recursively call the function till the end of rows
	 *
	 * */
	public function reindex_post($start_row=NULL, $limit=10)
	{
        $this->require_access('facets', 'edit');

        $start_row = max(0, (int) $start_row);
        $limit = min(100, max(1, (int) $limit));

        try{
			$output=$this->Facet_model->reindex($start_row, $limit, $loop=false);
			$output=array(
                'status'=>'success',
                'result'=>$output
			);
			$this->set_response($output, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
            $error_output=array(
				'status'=>'failed',
				'message'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
		}
    }
    



    public function clear_index_post()
    {
        $this->require_access('facets', 'edit');

        try{
            $output=$this->Facet_model->clear_index();
            $output=array(
                'status'=>'success'
            );
            $this->set_response($output, REST_Controller::HTTP_OK);			
        }
        catch(Exception $e){
            $error_output=array(
                'status'=>'failed',
                'message'=>$e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
        }
    }
    

    function reorder_post()
	{
		$this->require_access('facets', 'edit');

		try{
            // JSON body: {"tabs": {"all": ["year", ...], "microdata": null, ...}}. A list (empty
            // allowed: the tab shows no facets) is stored as facets_<type>; null removes the
            // setting, so the tab uses the All list again (for All: every enabled facet). Types
            // left out are not changed.
            $this->load->model("Configurations_model");
            $input = $this->raw_json_input();
            if (!is_array($input) || !isset($input['tabs']) || !is_array($input['tabs'])) {
                throw new Exception('JSON body with "tabs" required');
            }

            $known = array_keys($this->Facet_model->select_all());
            $saved = array();

            foreach ($this->Facet_model->ordering_types() as $type) {
                if (!array_key_exists($type, $input['tabs'])) {
                    continue;
                }
                $list = $input['tabs'][$type];

                if ($list === null) {
                    $this->Configurations_model->delete_by_name('facets_' . $type);
                    $saved[$type] = null;
                    continue;
                }

                $names = array();
                foreach ((array) $list as $name) {
                    if (is_string($name) && in_array($name, $known, true) && !in_array($name, $names, true)) {
                        $names[] = $name;
                    }
                }
                $this->Configurations_model->upsert('facets_' . $type, json_encode($names));
                $saved[$type] = $names;
            }

            $output=array(
                'status'=>'success',
                'ordering'=>$saved
            );
            $this->set_response($output, REST_Controller::HTTP_OK);			
        }
        catch(Exception $e){
            $error_output=array(
                'status'=>'failed',
                'message'=>$e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
        }
	}



    /**
     * 
     * 
     * Create/update facet
     * 
     * 
     */
    function index_post()
	{
		$this->require_access('facets', 'edit');

		try{
            $options=$this->raw_json_input();
            if (!is_array($options)) {
                throw new Exception('JSON body required');
            }

            $existing = isset($options['name']) ? $this->Facet_model->get_facet_by_name($options['name']) : null;

            // System facets: only the title can be changed.
            if ($existing && $existing['facet_type'] === 'core') {
                $title = isset($options['title']) ? trim((string) $options['title']) : '';
                if ($title === '') {
                    throw new Exception('Missing required fields: title');
                }
                $result = $this->Facet_model->create_facet(array('name' => $existing['name'], 'title' => $title));
                $this->set_response(array('status' => 'success', 'result' => $result, 'values_cleared' => false), REST_Controller::HTTP_OK);
                return;
            }

            $options['facet_type'] = 'user';

            $result=$this->Facet_model->create_facet($options);

            // A disabled facet is not indexed; drop the values it has, so none are left behind
            // (enabling it again needs a re-index).
            $values_cleared = false;
            if ($existing && (int) $existing['enabled'] === 1 && isset($options['enabled']) && (int) $options['enabled'] !== 1) {
                $this->Facet_model->clear_facet_values($existing['id']);
                $this->Facet_model->clear_facet_terms($existing['id']);
                $values_cleared = true;
            }

            $output=array(
                'status'=>'success',
                'options'=>$options,
                'result'=>$result,
                'values_cleared'=>$values_cleared
            );
            $this->set_response($output, REST_Controller::HTTP_OK);			
        }
        catch(Exception $e){
            $error_output=array(
                'status'=>'failed',
                'message'=>$e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
        }
	}


}