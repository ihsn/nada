<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<?php // a catalog page past what the search serves (see Catalog::_paging_gone_page()): answered 410, no search ?>
<div class="container catalog-page-gone my-5">
    <h1 class="h3"><?php echo html_escape(t('catalog_page_gone_title')); ?></h1>
    <p><?php echo html_escape(t('catalog_page_gone_message')); ?></p>
    <p><a class="btn btn-primary" href="<?php echo html_escape($catalog_url); ?>"><?php echo html_escape(t('catalog_page_gone_link')); ?></a></p>
</div>
