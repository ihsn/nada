<?php echo form_open(current_url(), array('class'=>'form access-terms-form'));?>
<h1><?php echo t('open_terms_and_conditions');?></h1>
<div class="access-terms"><?php echo t('open_terms_of_use');?></div>
<button type="submit" name="accept" value="1" class="btn btn-primary"><?php echo t('accept');?></button>
<?php if (isset($this->ajax)):?>
<input type="hidden" name="ajax" value="true"/>
<?php endif;?>
<?php echo form_close(); ?>
