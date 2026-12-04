<?php
// Admin > Facets (frontend/admin/facets). Keys are prefixed facets_ so they do not clash with
// the general language file, which the page loads too.

// Navigation and common
$lang['facets_title']              = "Facets";
$lang['facets_admin']              = "Admin";
$lang['facets_by_data_type']       = "Facets by data type";
$lang['facets_indexer']            = "Indexer";
$lang['facets_create']             = "Create Facet";
$lang['facets_crumb_create']       = "Create";
$lang['facets_crumb_edit']         = "Edit";
$lang['facets_edit']               = "Edit Facet";
$lang['facets_edit_system']        = "Edit System Facet";
$lang['facets_edit_title']         = "Edit title";
$lang['facets_action_edit']        = "Edit";
$lang['facets_terms']              = "Terms";
$lang['facets_delete']             = "Delete";
$lang['facets_cancel']             = "Cancel";
$lang['facets_save']               = "Save";
$lang['facets_dismiss']            = "Dismiss";
$lang['facets_loading']            = "Loading…";
$lang['facets_loading_facets']     = "Loading facets…";
$lang['facets_loading_facet']      = "Loading facet…";
$lang['facets_loading_terms']      = "Loading terms…";
$lang['facets_loading_stats']      = "Loading stats…";
$lang['facets_type_system']        = "System";
$lang['facets_type_custom']        = "Custom";
$lang['facets_enabled']            = "Enabled";
$lang['facets_disabled']           = "Disabled";
$lang['facets_choose_where']       = "Choose where it appears";

// Facets list
$lang['facets_saved_notice']       = "Facet \"%s\" saved.";
$lang['facets_saved_cleared']      = "It is disabled, so its indexed values were removed.";
$lang['facets_saved_reindex']      = "Re-index if you changed its mappings or enabled it.";
$lang['facets_open_indexer']       = "Open indexer";
$lang['facets_filter_all']         = "All (%d)";
$lang['facets_filter_system']      = "System (%d)";
$lang['facets_filter_custom']      = "Custom (%d)";
$lang['facets_no_custom']          = "No custom facets";
$lang['facets_no_custom_help']     = "Create a facet to filter the catalog by a metadata field.";
$lang['facets_not_shown_disabled'] = "Not shown (disabled)";
$lang['facets_not_shown_any']      = "Not shown on any tab";
$lang['facets_col_title']          = "Title";
$lang['facets_col_type']           = "Type";
$lang['facets_col_status']         = "Status";
$lang['facets_col_shown_on']       = "Shown on";
$lang['facets_col_terms']          = "Terms";
$lang['facets_delete_title']       = "Delete Facet";
$lang['facets_delete_confirm']     = "Delete \"%s\"?";
$lang['facets_delete_help']        = "Its indexed values are removed and it is taken off every catalog tab. This action cannot be undone.";
$lang['facets_deleted']            = "Facet deleted.";

// Facets by data type
$lang['facets_uses_all_list']      = "Uses the %s tab's list";
$lang['facets_inherit_notice']     = "This tab uses the %s tab's list, and follows any change made to it.";
$lang['facets_customize']          = "Customize";
$lang['facets_none_shown']         = "No facets are shown.";
$lang['facets_use_all_list']       = "Use %s tab's list";
$lang['facets_all_not_saved']      = "No list has been saved for this tab yet, so every enabled facet is shown. Save to keep this list.";
$lang['facets_col_facet']          = "Facet";
$lang['facets_col_show']           = "Show";
$lang['facets_disabled_tooltip']   = "This facet is disabled. Enable it on the Facets page to show it.";
$lang['facets_show_aria']          = "Show %s";
$lang['facets_empty_tab_warning']  = "No facets are switched on: this tab's sidebar shows no facets.";
$lang['facets_saved']              = "Saved.";
$lang['facets_all_tab']            = "All";

// Facet form
$lang['facets_details']            = "Facet Details";
$lang['facets_system_notice']      = "This is a system facet. Only its title can be changed; its values come from NADA. Choose the catalog tabs it shows on under \"Facets by data type\".";
$lang['facets_name']               = "Name";
$lang['facets_name_placeholder']   = "A short name with no spaces";
$lang['facets_name_hint']          = "Used as the unique identifier";
$lang['facets_field_title']        = "Title";
$lang['facets_title_placeholder']  = "Display title";
$lang['facets_status']             = "Status";
$lang['facets_status_hint']        = "Disabled: hidden on every catalog tab and not indexed";
$lang['facets_mappings']           = "Mappings";
$lang['facets_col_data_type']      = "Data Type";
$lang['facets_col_field']          = "Field";
$lang['facets_col_subfield']       = "Subfield (composite types)";
$lang['facets_col_filter']         = "Filter";
$lang['facets_col_filter_value']   = "Filter Value";
$lang['facets_select']             = "— Select —";
$lang['facets_custom_value']       = "Custom value…";
$lang['facets_save_failed']        = "Save failed.";
$lang['facets_load_failed']        = "Failed to load facet.";

// Terms
$lang['facets_no_terms']           = "No terms found";
$lang['facets_no_terms_help']      = "This facet has no indexed terms yet. Run the indexer to populate it.";
$lang['facets_terms_count']        = "%d terms";
$lang['facets_col_id']             = "ID";
$lang['facets_col_term']           = "Term";

// Indexer
$lang['facets_indexer_title']      = "Facet Indexer";
$lang['facets_back']               = "Back to Facets";
$lang['facets_indexer_help']       = "The facet index is not updated automatically. After making changes to facets or catalog data, run a re-index to update the search filters.";
$lang['facets_reindex']            = "Reindex Facets";
$lang['facets_stop']               = "Stop";
$lang['facets_clear_index']        = "Clear Index";
$lang['facets_entries_indexed']    = "%d entries indexed";
$lang['facets_index_stats']        = "Index Stats";
$lang['facets_index_empty']        = "Index is empty";
$lang['facets_index_empty_help']   = "Run \"Reindex Facets\" to populate the index.";
$lang['facets_col_rows']           = "Rows";
$lang['facets_indexing']           = "Indexing…";
$lang['facets_stopped']            = "Stopped";
$lang['facets_completed']          = "Completed";
$lang['facets_indexing_failed']    = "Indexing failed";
$lang['facets_clearing']           = "Clearing…";
$lang['facets_index_cleared']      = "Index cleared";
$lang['facets_clear_failed']       = "Clear failed";

// API errors
$lang['facets_err_load_facets']    = "Failed to load facets";
$lang['facets_err_not_found']      = "Facet not found";
$lang['facets_err_delete']         = "Delete failed";
$lang['facets_err_load_ordering']  = "Failed to load ordering";
$lang['facets_err_save_ordering']  = "Save failed";
$lang['facets_err_load_terms']     = "Failed to load terms";
$lang['facets_err_load_stats']     = "Failed to load stats";
