<?php
$field_labels=isset($field_labels) && is_array($field_labels) ? $field_labels : array();
$group_heading=!empty($field_labels['variable_group']) ? trim($field_labels['variable_group']) : t('variable_group');
?>
<h3><?php echo t('variable_groups');?></h3>

<h5 class="mt-3">
    <i class="fa fa-folder-open" aria-hidden="true"></i>
    <?php echo html_escape($group_heading);?>: <?php echo html_escape($variable_group['label']);?>
</h5>

<?php 
$v_fields=array();
foreach(array('universe','notes','txt','definition') as $field){
    $v_fields[$field]=!empty($field_labels[$field]) ? trim($field_labels[$field]) : t($field);
}
$v_fields['txt']=t('description');
?>

<?php foreach($v_fields as $field=>$field_label):?>
    <?php if (array_key_exists($field, $variable_group) && !empty($variable_group[$field])):?>
        <div class="mb-3">
            <strong><?php echo html_escape($field_label);?></strong>
            <div><?php echo nl2br(html_escape($variable_group[$field]));?></div>
        </div>
    <?php endif;?>
<?php endforeach;?>

<?php if (!empty($variable_group['concepts'])):?>
    <div class="mb-3">
        <strong><?php echo html_escape(!empty($field_labels['concepts']) ? trim($field_labels['concepts']) : t('concepts'));?></strong>
        <?php foreach($variable_group['concepts'] as $concept):?>
            <?php
            $concept_uri=isset($concept['uri']) ? $concept['uri'] : '';
            $concept_vocab=isset($concept['vocab']) ? $concept['vocab'] : '';
            $concept_text=isset($concept['concept']) ? $concept['concept'] : '';
            if ($concept_text===''){
                $concept_text=$concept_vocab!=='' ? $concept_vocab : $concept_uri;
                $concept_vocab='';
            }
            ?>
            <div>
                <?php if (preg_match('#^https?://#i',$concept_uri)):?>
                    <a href="<?php echo html_escape($concept_uri);?>" target="_blank" rel="noopener noreferrer"><?php echo html_escape($concept_text);?></a>
                <?php else:?>
                    <?php echo html_escape($concept_text);?>
                <?php endif;?>
                <?php if ($concept_vocab!==''):?>(<?php echo html_escape($concept_vocab);?>)<?php endif;?>
            </div>
        <?php endforeach;?>
    </div>
<?php endif;?>

<?php
$variables=$variable_group['variables'];
?>


<div class="variables-container" id="variable-list" >
<?php if ($variables): ?>
<h6 style="margin-top:20px;margin-bottom:25px;"><?php echo t('variables');?> <span class="badge badge-primary"><?php echo count($variables);?></span></h6>
    <div class="container-fluid table-variable-list data-dictionary ">
        <?php foreach($variables as $variable):?>
            <?php $tr_class=""; //if($tr_class=="row-color1") {$tr_class="row-color2";} else{ $tr_class="row-color1"; } ?>
            <div class="row var-row <?php echo $tr_class;?>" >
            <div class="icon-toggle"><i class="collapased_ fa fa-angle-down" aria-hidden="true"></i><i class="expanded_ fa fa-angle-up" aria-hidden="true"></i></div>            
                <div class="col-md-3 var-td p-1">
                    <a class="var-id" id="<?php echo md5($variable['vid']);?>" href="<?php echo site_url("catalog/$sid/variable/{$variable['vid']}");?>?name=<?php echo urlencode($variable['name']);?>"><?php echo html_escape($variable['name']);?></a>
                </div>
                <div class="col">
                    <div class="p-1">
                        <a class="var-id" id="<?php echo md5($variable['vid']);?>" href="<?php echo site_url("catalog/$sid/variable/{$variable['vid']}");?>?name=<?php echo urlencode($variable['name']);?>">
                            <?php echo html_escape($variable['labl']);?>
                        </a>
                    </div>                            
                </div>                    
            </div>
            <div class="row var-info-panel" id="pnl-<?php echo md5($variable['vid']);?>">
                <div class="panel-td p-4"></div>
            </div>                
        <?php endforeach;?>
    </div>    
<?php else: ?>
	<?php echo t('no_records_found');?>
<?php endif; ?>
</div>