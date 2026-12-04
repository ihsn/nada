<?php
/**
 * Public Vue catalog layout — same header/footer chrome as default layout,
 * with a lean head (no Google Fonts / classic catalog CSS).
 */
header('Expires: Sat, 26 Jul 1997 05:00:00 GMT');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');

$menu_horizontal = TRUE;
$active_theme = $this->template->theme();
$bootstrap_theme = 'themes/' . $active_theme;
$theme_dir = rtrim(FCPATH, '/\\') . '/themes/' . $active_theme . '/';
$fallback_theme_dir = rtrim(FCPATH, '/\\') . '/themes/nada52/';
$head_vue_file = is_file($theme_dir . 'head_vue.php')
    ? $theme_dir . 'head_vue.php'
    : $fallback_theme_dir . 'head_vue.php';
$header_file = $theme_dir . 'header.php';
$footer_file = $theme_dir . 'footer.php';

$data = array();
$this->load->helper('menu');
$data['menus'] = $this->Menu_model->get_published_menu_tree();

$uri_ = $this->uri->segment_array();
foreach ($uri_ as $key => $val) {
    if (is_numeric($val)) {
        unset($uri_[$key]);
    }
}
$uri_ = implode('-', $uri_);

// Match default layout width (`container`) — Vue search UI is designed for that.
$content_wrap_class = 'container default-wrapper catalog-vue-wrapper page-' . $this->uri->segment(1) . ' ' . $uri_;
if (isset($body_class)) {
    $content_wrap_class = $body_class . ' page-' . $this->uri->segment(1) . ' ' . $uri_;
}

$use_cdn = true;
?>
<!DOCTYPE html>
<html lang="<?php echo html_escape(ci_lang_to_iso()); ?>">

<head>
    <?php require_once $head_vue_file; ?>
</head>

<body class="catalog-vue-body">

    <a class="skip-link sr-only sr-only-focusable" href="#main-content"><?php echo t('skip_to_main_content'); ?></a>

    <?php include_once $header_file; ?>

    <div id="main-content" tabindex="-1" class="wp-page-body <?php echo $content_wrap_class; ?>">
        <div class="body-content-wrap theme-nada-2">

            <div class="container">
                <?php $breadcrumbs_str = $this->breadcrumb->to_string(); ?>
                <?php if ($breadcrumbs_str != '') : ?>
                    <ol class="breadcrumb wb-breadcrumb">
                        <?php echo $breadcrumbs_str; ?>
                    </ol>
                <?php endif; ?>
            </div>

            <?php echo isset($content) ? $content : ''; ?>
        </div>
    </div>

    <?php include_once $footer_file; ?>
</body>

</html>
