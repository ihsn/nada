<?php /* $link is escaped by the driver (form_prep) */ ?>
<div class="remote-data-access">
	<h1><?php echo t('remote_title');?></h1>
	<p><?php echo t('data_is_available_from_external_repository');?></p>
	<a class="btn btn-primary" href="<?php echo $link;?>" target="_blank" rel="noopener"><?php echo t('go_to_external_repository');?> <i class="fas fa-external-link-alt" aria-hidden="true"></i><span class="sr-only"> (<?php echo t('open_in_new_window');?>)</span></a>
	<div class="remote-access-link text-muted small mt-2"><?php echo $link;?></div>
</div>
