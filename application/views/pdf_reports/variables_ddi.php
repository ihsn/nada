<style>
    .fld-inline .fld-name{color:gray;}
    .fld-container,.clear{clear:both;}

    .var-breadcrumb{
        list-style:none;
        clear:both;
        margin-bottom:25px;
        color:gray;
    }

    .var-breadcrumb li{display:inline;}
    .variables-container .bar-container {min-width:150px;}
    .xsl-warning{display:none}
    h2,
    .xsl-subtitle{font-size:14px!important;}
    .variable-title{border-left:8px solid gainsboro;padding-left:5px;}
</style>

<?php if(empty($variables)){return;}?>

<?php foreach($variables as $variable):?>
<?php
$variable_metadata_display = (isset($variable['metadata']) && is_array($variable['metadata']))
    ? $variable['metadata']
    : array();
//response unit: canonical var_respunit; older DDI imports stored var_resp_unit
if (empty($variable_metadata_display['var_respunit']) && !empty($variable_metadata_display['var_resp_unit'])) {
    $variable_metadata_display['var_respunit'] = $variable_metadata_display['var_resp_unit'];
}
if (isset($variable_metadata_display['var_catgry']) && is_array($variable_metadata_display['var_catgry'])) {
    $variable_metadata_display['var_catgry'] = merge_var_catgry_invd_sysmiss_display(
        $variable_metadata_display['var_catgry'],
        isset($variable_metadata_display['var_sumstat']) ? $variable_metadata_display['var_sumstat'] : array()
    );
}
?>

<div class="variable-container">
    <h2 class="variable-title"><?php echo strtoupper($variable['name']). ': '.$variable['labl'];?></h2>
    <strong><?php echo t('data_file');?>: <?php echo $file['file_name'];?></strong>
    
    <h3 class="xxsl-subtitle"><?php echo t('overview');?></h3>

    <div class="xrow">
    <?php if(isset($variable['metadata']['var_sumstat'])):?>
        
            <?php foreach($variable['metadata']['var_sumstat'] as $sumstat): $sumstat=(object)$sumstat; ?>
                <?php $wgtd=isset($sumstat->wgtd) && $sumstat->wgtd=='wgtd' ? '_wgtd' : '';?>
                <span class="fld-inline sum-stat sum-stat-<?php echo $sumstat->type;?>-<?php echo $wgtd;?>">
                    <span class="fld-name sum-stat-type"><?php echo t('var_'.$sumstat->type. $wgtd);?>: </span>
                    <span class="fld-value sum-stat-value" ><?php echo $sumstat->value;?></span>
                    <span>&nbsp;&nbsp;&nbsp;&nbsp;</span>
                </span>
            <?php endforeach;?>
        
    <?php endif;?>

    <!--other stats-->
    <?php
    $stat_keys=array("var_intrvl","var_dcml","var_loc_start_pos","var_loc_end_pos","loc_width");
    ?>
        
    <div class="col-md-6">
        <?php foreach($stat_keys as $stat_key):?>
            <?php if (array_key_exists($stat_key,$variable['metadata']) && $variable['metadata'][$stat_key]!==null ):?>
            <?php $stat=$variable['metadata'][$stat_key];?>
            <span class="fld-inline sum-stat sum-stat-<?php echo $stat_key;?>">
                <span class="fld-name sum-stat-type"><?php echo t($stat_key);?>: </span>
                <span class="fld-value sum-stat-value"><?php echo t($stat);?></span>
                <span>&nbsp;&nbsp;&nbsp;&nbsp;</span>
            </span>
            <?php endif;?>
        <?php endforeach;?>

        <?php if (isset($variable['metadata']['var_val_range'])):?>
        <span class="fld-inline sum-stat sum-stat-range">
            <span class="fld-name sum-stat-type"><?php echo t('var_range');?>: </span>
                <?php $range=$variable['metadata']['var_val_range'];?>
                <?php  $range=(object)$range; ?>
                <span class="fld-value sum-stat-value">
                <?php echo @$range->min;?> - <?php echo @$range->max;?>
            </span>
            <span>&nbsp;&nbsp;&nbsp;&nbsp;</span>
        </span>
        <?php endif;?>
        
        <?php if (isset($variable['metadata']['var_format'])):?>
        <span class="fld-inline sum-stat var-format">
            <span class="fld-name var-format-fld"><?php echo t('var_format');?>: </span>
            <?php $format=$variable['metadata']['var_format'];?>
            <?php  $format=(object)$format; ?>
            <span class="fld-value format-value"><?php echo t(@$format->type);?></span>
            <span>&nbsp;&nbsp;&nbsp;&nbsp;</span>
        </span>
        <?php endif;?>

        <?php
            $wgt_info = variable_weight_info(isset($variable['metadata']) ? $variable['metadata'] : array());
            $wgt_is_weight = $wgt_info['is_weight'];
            $wgt_ref_vid = $wgt_info['weight_vid'];
        ?>
        <?php if ($wgt_is_weight):?>
        <span class="fld-inline sum-stat var_is_wgt">
            <span class="fld-name var-fld-var_is_wgt"><?php echo t('var_is_wgt');?>: </span>
            <span class="fld-value var_is_wgt-value"><?php echo t('yes');?></span>
            <span>&nbsp;&nbsp;&nbsp;&nbsp;</span>
        </span>
        <?php endif;?>

        <?php if ($wgt_ref_vid !== null):?>
        <span class="fld-inline sum-stat var_wgt">
            <span class="fld-name var-fld-var_wgt"><?php echo t('var_wgt');?>: </span>
            <span class="fld-value var_wgt-value"><a href="<?php echo html_escape(site_url('catalog/'.$file['sid'].'/variable/'.$file['file_id'].'/'.rawurlencode($wgt_ref_vid)));?>"><?php echo html_escape($wgt_ref_vid);?></a></span>
            <span>&nbsp;&nbsp;&nbsp;&nbsp;</span>
        </span>
        <?php endif;?>

    </div>
    </div>

    
    <div class="clear"></div>

    <!-- data_collection -->
    <?php echo render_group('questions_n_instructions',
        $fields=array(
            "var_qstn_preqtxt"=>'text',
            "var_qstn_qstnlit"=> 'text',
            "var_catgry"=>'var_category',
            "var_qstn_postqtxt"=>'text',
            "var_qstn_ivulnstr"=>'text',
            "var_qstn_ivuinstr"=>'text'
        ),
        $variable_metadata_display);
    ?>

    <!-- description -->
    <?php echo render_group('description',
        $fields=array(
            "var_txt"=>'text',
            "var_universe"=>'text',
            "var_respunit"=>'text'
        ),
        $variable_metadata_display);
    ?>

    <?php echo render_group('concept',
        $fields=array(
            "var_concept"=>'array'
        ),
        $variable_metadata_display);
    ?>


    <?php echo render_group('imputation_n_derivation',
        $fields=array(
            "var_imputation"=>'text',
            "var_codinstr"=>'text',
            "var_derivation"=>'text'
        ),
        $variable_metadata_display);
    ?>

    <?php echo render_group('others',
        $fields=array(
            "var_security"=>'text',
            "var_notes"=>'text'
        ),
        $variable_metadata_display);
    ?>

<!--end-container-->
</div>

<div style="padding-bottom:15px;margin-top:10px;border-top:1px solid gainsboro;">&nbsp;</div>
<line-break/>
<?php endforeach;?>
