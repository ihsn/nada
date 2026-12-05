<?php defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Sidebar facets from nada-ai's facet counts (POST /studies/search `facets`, see nada-ai
 * docs/studies-search-facets.md).
 *
 * nada-ai counts ids; this adds the labels from the reference tables (no joins over surveys) and returns each facet in
 * the shape Search_helper_model / Facet_model give the sidebar, so CatalogFacets.vue reads both alike. A value this
 * catalog no longer knows (deleted country, unpublished repository, ...) is left out.
 */
class Catalog_facet_labels
{
    /** Sidebar filter name (facets_<tab> setting) => nada-ai facet key. */
    const FACET_KEYS = array(
        'country'    => 'countries',
        'region'     => 'regions',
        'collection' => 'collections',
        'dtype'      => 'form_ids',
        'data_class' => 'data_class_ids',
        'tag'        => 'tags',
        'database'   => 'databases',
        'year'       => 'years',
    );

    /** @var CI_Controller */
    private $ci;

    public function __construct()
    {
        $this->ci =& get_instance();
    }

    /**
     * The nada-ai `facets` request for the sidebar filters that are shown, user facets by name. $enabled is the
     * tab's explicit list (Catalog_browse_service::set_enabled_filters()): empty means the tab shows no facets.
     *
     * @param string[] $enabled     enabled sidebar filters (facets_<tab>)
     * @param string[] $user_facets names of the user-defined facets
     * @param bool     $central     collections are shown in the central catalog only
     * @return array{keys: string[], user: string[]}
     */
    public function request(array $enabled, array $user_facets, $central)
    {
        $keys = array();
        foreach (self::FACET_KEYS as $filter => $key) {
            if ($filter === 'collection' && !$central) {
                continue;
            }
            if (in_array($filter, $enabled, true)) {
                $keys[] = $key;
            }
        }
        $user = array();
        foreach ($user_facets as $name) {
            if (in_array($name, $enabled, true)) {
                $user[] = $name;
            }
        }
        return array('keys' => $keys, 'user' => $user);
    }

    /**
     * The sidebar facets from nada-ai's counts.
     *
     * A selected value the result has none of (another filter excludes it) is not among nada-ai's buckets; it is kept
     * with a count of 0, so the sidebar still shows it, ticked, to untick.
     *
     * @param array $counts      the response's `facets`: {values: {key: {buckets: [{value, count}]}}, user: {...}, years}
     * @param array $user_facets Facet_model rows of the user-defined facets (id, name, title)
     * @param array $selected    the request's selected values: nada-ai facet key (or user facet name) => string[]
     * @return array facets keyed as Catalog_browse_service::load_facets_data() keys them
     */
    public function build(array $counts, array $user_facets, array $selected = array())
    {
        $values = isset($counts['values']) && is_array($counts['values']) ? $counts['values'] : array();
        $with_selected = function (array $buckets, $key) use ($selected) {
            $out = array();
            foreach ($buckets as $bucket) {
                $out[(string) $bucket['value']] = (int) $bucket['count'];
            }
            foreach ($selected[$key] ?? array() as $value) {
                if (!isset($out[(string) $value])) {
                    $out[(string) $value] = 0;
                }
            }
            return $out;
        };
        $found = function ($key) use ($values, $with_selected) {
            return $with_selected($values[$key]['buckets'] ?? array(), $key);
        };

        $facets = array(
            'countries'    => $this->countries($found('countries')),
            'regions'      => $this->regions($found('regions')),
            'repositories' => $this->repositories($found('collections')),
            'da_types'     => $this->data_access_types($found('form_ids')),
            'data_class'   => $this->data_classifications($found('data_class_ids')),
            'tags'         => $this->tags($found('tags')),
            'databases'    => $this->databases($found('databases')),
        );

        $years = $counts['years'] ?? null;
        $facets['years'] = array(
            'min_year' => is_array($years) && $years['min'] !== null ? (int) $years['min'] : 0,
            'max_year' => is_array($years) && $years['max'] !== null ? (int) $years['max'] : 0,
        );

        $user_counts = isset($counts['user']) && is_array($counts['user']) ? $counts['user'] : array();
        foreach ($user_facets as $facet) {
            $buckets = $with_selected($user_counts[$facet['name']]['buckets'] ?? array(), $facet['name']);
            $facets[$facet['name']] = array(
                'type'   => 'user',
                'title'  => $facet['title'],
                'values' => $this->facet_terms((int) $facet['id'], $buckets),
            );
        }

        return $facets;
    }

    /** @param array<string, int> $found id => count */
    private function countries(array $found)
    {
        if (empty($found)) {
            return array();
        }
        $this->ci->db->select('countryid as id, name as title, iso as iso3');
        $this->ci->db->where_in('countryid', array_map('intval', array_keys($found)));
        $this->ci->db->order_by('name', 'ASC');
        $out = array();
        foreach ($this->ci->db->get('countries')->result_array() as $row) {
            $row['found'] = $found[(string) $row['id']];
            $out[$row['id']] = $row;
        }
        return $out;
    }

    private function regions(array $found)
    {
        if (empty($found)) {
            return array();
        }
        $this->ci->db->select('parent_regions.title as group_name, regions.id, regions.title, regions.weight');
        $this->ci->db->join('regions as parent_regions', 'parent_regions.id = regions.pid', 'inner');
        $this->ci->db->where_in('regions.id', array_map('intval', array_keys($found)));
        $this->ci->db->order_by('parent_regions.id, regions.weight');
        $out = array();
        foreach ($this->ci->db->get('regions')->result_array() as $row) {
            $row['found'] = $found[(string) $row['id']];
            $out[$row['id']] = $row;
        }
        return $out;
    }

    private function repositories(array $found)
    {
        if (empty($found)) {
            return array();
        }
        $this->ci->db->select('r.repositoryid as id, r.pid, r.title, r.repositoryid, rsections.title as group_name');
        $this->ci->db->join('repository_sections rsections', 'r.section = rsections.id', 'left');
        $this->ci->db->where('r.ispublished', 1);
        $this->ci->db->where_in('r.repositoryid', array_map('strval', array_keys($found)));
        $this->ci->db->order_by('r.weight');
        // the search index may hold a repositoryid in another case than the table ("lsms" / "LSMS"): the collation
        // matches either in where_in, so look the count up the same way
        $found_ci = $this->merge_case($found);
        $out = array();
        foreach ($this->ci->db->get('repositories r')->result_array() as $row) {
            $row['found'] = $found_ci[strtolower((string) $row['repositoryid'])] ?? 0;
            $out[$row['id']] = $row;
        }
        return $out;
    }

    private function data_access_types(array $found)
    {
        if (empty($found)) {
            return array();
        }
        $this->ci->db->select('formid as id, model as code');
        $this->ci->db->where_in('formid', array_map('intval', array_keys($found)));
        $out = array();
        foreach ($this->ci->db->get('forms')->result_array() as $row) {
            $row['title'] = t('legend_data_' . $row['code']);
            $row['found'] = $found[(string) $row['id']];
            $out[(string) $row['id']] = $row;
        }
        return $out;
    }

    /** false when data classifications are turned off, as Search_helper_model::get_active_data_classifications(). */
    private function data_classifications(array $found)
    {
        $this->ci->load->model('Configurations_model');
        if (!$this->ci->Configurations_model->is_data_classifications_enabled()) {
            return false;
        }
        if (empty($found)) {
            return array();
        }
        $this->ci->db->select('id, code');
        $this->ci->db->where_in('id', array_map('intval', array_keys($found)));
        $out = array();
        foreach ($this->ci->db->get('data_classifications')->result_array() as $row) {
            $row['title'] = t('data_class_' . $row['code']);
            $row['found'] = $found[(string) $row['id']];
            $out[(string) $row['id']] = $row;
        }
        return $out;
    }

    /**
     * Tags are their own labels, one per tag whatever its case ("Test", "test" and "TEST" are one tag, as in the
     * database's facet and the tag filter), shown as the database shows it; ordered as
     * Search_helper_model::get_active_tags() orders them.
     */
    private function tags(array $found)
    {
        $found = $this->merge_case($found);
        if (empty($found)) {
            return array();
        }

        // the database's form of each tag: grouped by the collation, as get_active_tags() groups them
        $this->ci->db->select('tag');
        $this->ci->db->where_in('tag', array_map('strval', array_keys($found)));
        $this->ci->db->group_by('tag');
        $label = array();
        foreach ($this->ci->db->get('survey_tags')->result_array() as $row) {
            $key = mb_strtolower((string) $row['tag'], 'UTF-8');
            if (!isset($label[$key])) {
                $label[$key] = (string) $row['tag'];
            }
        }

        $out = array();
        foreach ($found as $key => $count) {
            $tag = isset($label[$key]) ? $label[$key] : $key;
            $out[$tag] = array('id' => $tag, 'title' => $tag, 'found' => $count);
        }
        krsort($out, SORT_STRING | SORT_FLAG_CASE);
        return $out;
    }

    /**
     * Counts keyed by value, merged without case and keyed in lower case. An index built before its values were
     * lowercased (or nada-ai's) may count "Test" and "test" apart: their counts are added, which counts a study
     * holding both forms twice, as the database's tag facet does.
     */
    private function merge_case(array $found)
    {
        $out = array();
        foreach ($found as $value => $count) {
            $key = mb_strtolower((string) $value, 'UTF-8');
            $out[$key] = ($out[$key] ?? 0) + (int) $count;
        }
        return $out;
    }

    private function databases(array $found)
    {
        if (empty($found)) {
            return array();
        }
        $this->ci->db->select('id, idno, title');
        $this->ci->db->where('type', 'timeseriesdb');
        $this->ci->db->where('published', 1);
        $this->ci->db->where_in('idno', array_map('strval', array_keys($found)));
        $this->ci->db->order_by('title', 'ASC');
        $out = array();
        foreach ($this->ci->db->get('surveys')->result_array() as $row) {
            $out[$row['idno']] = array(
                'id'    => (int) $row['id'],
                'idno'  => $row['idno'],
                'title' => $row['title'],
                'found' => $found[(string) $row['idno']],
            );
        }
        return $out;
    }

    private function facet_terms($facet_id, array $found)
    {
        if (empty($found)) {
            return array();
        }
        $this->ci->db->select('id, value as title');
        $this->ci->db->where('facet_id', $facet_id);
        $this->ci->db->where_in('id', array_map('intval', array_keys($found)));
        $this->ci->db->order_by('value', 'ASC');
        $out = array();
        foreach ($this->ci->db->get('facet_terms')->result_array() as $row) {
            $row['found'] = $found[(string) $row['id']];
            $out[$row['id']] = $row;
        }
        return $out;
    }
}
