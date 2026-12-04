<?php
header( 'Expires: Sat, 26 Jul 1997 05:00:00 GMT' );
header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s' ) . ' GMT' );
header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
header( 'Cache-Control: post-check=0, pre-check=0', false );
header( 'Pragma: no-cache' );

$menu_horizontal = TRUE;
$bootstrap_theme = 'themes/' . $this->template->theme();

$data = array();
$this->load->helper('menu');
//side menu
$data['menus'] = $this->Menu_model->get_published_menu_tree();
$sidebar = $this->load->view('default_menu', $data, true);

// Inject current pages as classes in the body wrapper 
$uri_ = $this->uri->segment_array();
foreach ($uri_ as $key => $val) {
    if (is_numeric($val)) {
        unset($uri_[$key]);
    }
}
$uri_ = implode("-", $uri_);


//default page content wrapper class
$content_wrap_class = "container default-wrapper page-" . $this->uri->segment(1) . " " . $uri_;
if (isset($body_class)) {
    $content_wrap_class = $body_class . " " . "page-" . $this->uri->segment(1) . " " . $uri_;
}

$use_cdn = true;

?>
<!DOCTYPE html>
<html lang="<?php echo html_escape(ci_lang_to_iso()); ?>">

<head>
    <?php require_once 'head.php'; ?>
</head>

<body>

    <a class="skip-link sr-only sr-only-focusable" href="#main-content"><?php echo t('skip_to_main_content'); ?></a>

    <!-- site header -->
    <?php include_once 'header.php'; ?>

    <!-- page body -->
    <div id="main-content" tabindex="-1" class="wp-page-body <?php echo $content_wrap_class; ?>">

        <div class="body-content-wrap theme-nada-2">

            <!--breadcrumbs -->
            <div class="container">
                <?php $breadcrumbs_str = $this->breadcrumb->to_string(); ?>
                <?php if ($breadcrumbs_str != '') : ?>
                    <ol class="breadcrumb wb-breadcrumb">
                        <?php echo $breadcrumbs_str; ?>
                    </ol>
                <?php endif; ?>
            </div>
            <!-- /breadcrumbs -->

            <?php echo isset($content) ? $content : ''; ?>
        </div>
    </div>

    <!-- page footer -->
    <?php include_once 'footer.php'; ?>
</body>

</html>