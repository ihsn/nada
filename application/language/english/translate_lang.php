<?php 

$lang['translate']="Translate";
$lang['all_languages']="All languages";
$lang['translator_help_title']="Help with translating";
$lang['translator_help_text']="Click on a language file to edit the translations.";
$lang['base_language']="Base language";
$lang['import_language']="Import language";
$lang['source']="Source";
$lang['completion']="Completion";
$lang['lang_official']="Official";
$lang['lang_custom']="Custom";
$lang['create_new_language']="Create new language";
$lang['language_name']="Language name";
$lang['language_name_hint']="Enter a valid language code (e.g. arabic)";
$lang['import_language_hint'] = 'Upload a zip file exported from this application. The zip must contain a single top-level folder named after the language (e.g. french/) with JSON translation files inside (e.g. general_lang.json). Each file is validated: only known keys from the English language files are imported, and all values are checked for safety before being saved.';
$lang['import_zip_label'] = 'Language zip file';

$lang['select_language_to_translate']="Select language to translate";
$lang['lang_modified']="Modified";
$lang['lang_modified_title']="Official language with local userdata overrides";
$lang['lang_official_title']="Shipped with the application";
$lang['lang_custom_title']="Created in userdata only";
$lang['keys_translated']="keys translated";
$lang['files_missing']="files missing";
$lang['translate_reset_file_confirm']="Remove the userdata override for this file and fall back to the official translation?";

//translation search
$lang['search_all_files']="Search all files";
$lang['translate_search_placeholder']="Search key, English text or translation";
$lang['show_only_missing']="Show only missing translations";
$lang['filter_this_file']="Filter this file by key, English text or translation";
$lang['translate_fill_empty_with_source']="Copy source text to empty fields";
$lang['translate_filled_with_source']="%d empty fields filled with the source text. Click Save to keep them.";
$lang['search_all_files_help']="Enter text to search the key, English text and translation in all files of this language, or tick \"Show only missing translations\" to list what still needs translating.";
$lang['search_results_limited']="Showing the first %d results. Refine your search to narrow them down.";
$lang['search_col_file_key']="File / Key";
$lang['search_results_count']="results";
$lang['search_no_results']="No matching translations found.";
$lang['search_not_translated']="Not translated";


/* End of file translate_lang.php */
/* Location: ./application/language/english/translate_lang.php */