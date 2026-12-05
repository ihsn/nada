<?php  if ( ! defined('BASEPATH')) exit('No direct script access allowed');
/**
 * Create custom pager
 *
 * @access	public
 * @param	total_records	number of total records
 * @param	limit			how many pages to show
 * @param	current_page	current page - gets highlighted as active
 * @param	adjacents		how many page numbers to show before and after current page
 * @param   page_url        page url
 * @param   paging          optional: the search result (its max_offset, next_cursor, prev_cursor,
 *                          found_is_lower_bound). With a max_offset, page numbers stop at max_offset/limit and
 *                          the search continues with Previous/Next links that carry a cursor (data-cursor, ?cursor=).
 *
 * @return	string	httml formatted pager
 */	
if ( ! function_exists('pager'))
{
    function pager($total_records, $limit = null, $current_page = null, $adjacents = null, $page_url='', $paging = null)
    {
        $limit = max(1, (int) $limit);
        $current_page = max(1, (int) $current_page);
        $total_pages = (int) ceil($total_records / $limit);

        // pages reached by number: up to the search's max_offset (past it: cursors)
        $max_offset = is_array($paging) && !empty($paging['max_offset']) ? (int) $paging['max_offset'] : 0;
        $numbered_pages = $max_offset > 0 ? min($total_pages, (int) floor($max_offset / $limit)) : $total_pages;
        $next_cursor = is_array($paging) ? (string) ($paging['next_cursor'] ?? '') : '';
        $prev_cursor = is_array($paging) ? (string) ($paging['prev_cursor'] ?? '') : '';
        $more_by_cursor = $max_offset > 0 && ($total_pages > $numbered_pages || !empty($paging['found_is_lower_bound']));

        if ($total_pages < 2 && $next_cursor === '' && $prev_cursor === '')
        {
            return false;
        }

        $search_qs='?'.get_querystring( array('tab_type','ps','sk', 'vk', 'vf','view','topic','country','from','to','sort_by','sort_order','collection'));
        $page_link = function ($page) use ($page_url, $search_qs) {
            return site_url("$page_url/").$search_qs.'&page='.$page;
        };
        $cursor_link = function ($page, $cursor) use ($page_url, $search_qs) {
            return site_url("$page_url/").$search_qs.'&page='.$page.'&cursor='.rawurlencode($cursor);
        };

        // crawlers follow the first pages only: a cursor link, or a page number past this, is rel="nofollow"
        // (the studies are on the first pages too; deeper pages are search-page variants, endless with cursors)
        $follow_pages = 10;
        $rel = function ($page, $by_cursor = false) use ($follow_pages) {
            return ($by_cursor || $page > $follow_pages) ? ' rel="nofollow"' : '';
        };

        $output=array();

        // First: on any page after the first, also one reached by cursor
        if ($current_page>1)
        {
            $output[]=sprintf('<li class="page-item"><a href="%s" class="page-link" data-page="1" title="%s"> &laquo; </a></li>',
                html_escape($page_link(1)), t('page_first'));
        }

        // Previous: by cursor on a page reached by cursor, else by number
        if ($prev_cursor !== '')
        {
            $output[]=sprintf('<li class="page-item"><a href="%s" class="page-link" data-page="%d" data-cursor="%s"%s>%s </a></li>',
                html_escape($cursor_link($current_page-1, $prev_cursor)), $current_page-1, html_escape($prev_cursor), $rel(0, true), t('prev'));
        }
        elseif ($current_page>1 && $current_page-1 <= $numbered_pages)
        {
            $output[]=sprintf('<li class="page-item"><a href="%s" class="page-link" data-page="%d"%s>%s </a></li>',
                html_escape($page_link($current_page-1)), $current_page-1, $rel($current_page-1), t('prev'));
        }

        // page numbers, around the current page, within the numbered pages
        if ($numbered_pages >= 1)
        {
            $result = range(1, $numbered_pages);
            if (($adjacents = floor($adjacents / 2) * 2 + 1) >= 1)
            {
                $result = array_slice($result, max(0, min(count($result) - $adjacents, intval($current_page) - ceil($adjacents / 2))), $adjacents);
            }
            foreach($result as $page)
            {
                $css = ($page==$current_page) ? 'active' : '';
                $output[]=sprintf('<li class="page-item"><a href="%s" class="page-link %s" data-page="%s"%s>%s</a></li>',
                    html_escape($page_link($page)), $css, $page, $rel($page), $page);
            }
        }
        if ($current_page > $numbered_pages && $numbered_pages >= 1)
        {
            // a page past the numbered ones (reached by cursor): its number, not a link; "..." only where pages are
            // left out between the last number shown and it
            $last_shown = isset($result) && $result ? (int) end($result) : 0;
            if ($current_page > $last_shown + 1) {
                $output[]='<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
            }
            $output[]=sprintf('<li class="page-item active"><span class="page-link">%d</span></li>', $current_page);
        }

        // Next: by cursor where the result has one, else by number
        if ($next_cursor !== '')
        {
            $output[]=sprintf('<li class="page-item"><a href="%s" class="page-link" data-page="%d" data-cursor="%s"%s> %s </a></li>',
                html_escape($cursor_link($current_page+1, $next_cursor)), $current_page+1, html_escape($next_cursor), $rel(0, true), t('next'));
        }
        elseif ($current_page<$numbered_pages)
        {
            $output[]=sprintf('<li class="page-item"><a href="%s" class="page-link" data-page="%d"%s> %s </a></li>',
                html_escape($page_link($current_page+1)), $current_page+1, $rel($current_page+1), t('next'));
        }

        // Last: only when the last page is reached by number
        if ($current_page<$numbered_pages && !$more_by_cursor)
        {
            $output[]=sprintf('<li class="page-item"><a href="%s" class="page-link" data-page="%s" title="%s"%s>&raquo;</a></li>',
                html_escape($page_link($numbered_pages)), $numbered_pages, t('Last'), $rel($numbered_pages));
        }

        $pager='<ul class="pagination pagination-md custom-pager">';
        $pager.=implode('',$output);
        $pager.=' </ul>';
        return $pager;
    }
}

/**
 * A search result's match count for display: "100,000+" when the count stopped at a cap (found_is_lower_bound).
 */
if ( ! function_exists('pager_found_label'))
{
    function pager_found_label(array $result)
    {
        return number_format((int) ($result['found'] ?? 0)) . (!empty($result['found_is_lower_bound']) ? '+' : '');
    }
}



/* End of file pagination_helper.php */
/* Location: ./application/helpers/pagination_helper.php */
