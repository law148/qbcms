<?php
/**
 * 功能页面设置表单（四个设置页共用片段）
 *
 * 供 专题列表页 / 留言板 / 标签云 / 友情链接 四个设置页 include，统一三段式：
 * 封面图 → SEO（标题/关键词/描述） → 页面模板
 *
 * 接收变量：
 * @var string $psTitle      页面标题，如「专题列表页设置」
 * @var string $psDesc       副标题说明
 * @var string $psAction     保存地址，如 admin_url('Topic', 'saveSettings')
 * @var string $psPrefix     settings 键前缀，如 topic_list（键为 topic_list_image / topic_list_seo_title ...）
 * @var array  $psValues     现有值 [image, seo_title, seo_keywords, seo_description, template]
 * @var array  $psTemplates  模板候选 [存值 => 显示名]（只含列表类模板）
 * @var string $psDefault    默认模板说明，如「topic_list.html」
 */

require_once __DIR__ . '/media.php';

$psTitle       = isset($psTitle) ? (string)$psTitle : '页面设置';
$psDesc        = isset($psDesc) ? (string)$psDesc : '';
$psAction      = isset($psAction) ? (string)$psAction : '';
$psPrefix      = isset($psPrefix) ? (string)$psPrefix : '';
$psValues      = isset($psValues) && is_array($psValues) ? $psValues : [];
$psTemplates   = isset($psTemplates) && is_array($psTemplates) ? $psTemplates : [];
$psDefault     = isset($psDefault) ? (string)$psDefault : '';

$psImage   = e($psValues['image'] ?? '');
$psSeoTitle = e($psValues['seo_title'] ?? '');
$psSeoKw   = e($psValues['seo_keywords'] ?? '');
$psSeoDesc = e($psValues['seo_description'] ?? '');
$psTpl     = (string)($psValues['template'] ?? '');

$psSaved = (int)input('saved', 0, 'get');
$psImageId   = $psPrefix . '-image';
$psPreviewId = $psPrefix . '-thumb-preview';
?>

<?php if (!empty($psSaved)): ?>
<div class="alert alert-success"><strong>&#10003; 保存成功！</strong> 页面设置已更新。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo e($psTitle); ?></h2>
        <?php if ($psDesc !== ''): ?><p class="page-desc"><?php echo e($psDesc); ?></p><?php endif; ?>
    </div>
</div>

<form method="post" action="<?php echo $psAction; ?>" class="settings-form">
    <?php echo csrf_field(); ?>

    <!-- ===== 封面图 ===== -->
    <div class="panel">
        <div class="panel-header" style="border-left: 4px solid #52c41a;">
            <h3>封面图</h3>
        </div>
        <div class="panel-body">
            <div class="form-group">
                <div class="thumb-layout">
                    <div class="thumb-preview" id="<?php echo e($psPreviewId); ?>">
                        <?php if ($psImage !== ''): ?>
                        <img src="<?php echo $psImage; ?>" alt="封面图" style="max-height: 140px; max-width: 100%; object-fit: cover;">
                        <?php else: ?>
                        <div class="thumb-placeholder">暂无封面图</div>
                        <?php endif; ?>
                    </div>
                    <div class="thumb-info">
                        <input type="text" name="<?php echo e($psPrefix); ?>_image" id="<?php echo e($psImageId); ?>"
                               value="<?php echo $psImage; ?>" placeholder="图片 URL 或上传后自动填充" class="form-control">
                        <div class="thumb-actions">
                            <?php echo \qbcms\Core\MediaPicker::pickerMarkup($psImageId, [
                                'browse_scope'  => 'content',
                                'preview_id'   => $psPreviewId,
                                'button_text'  => '上传图片',
                                'button_class' => 'btn btn-primary',
                                'subdir'       => 'image',
                                'watermark'    => false,
                                'with_browse'  => true,
                                'browse_text'  => '从文件库选择',
                                'browse_dir'   => 'image',
                                'clear_text'   => '清空',
                                'clear_class'  => 'btn btn-primary',
                                'placeholder'  => '<div class="thumb-placeholder">暂无封面图</div>',
                            ]); ?>
                        </div>
                        <div class="hint">留空则前台不输出头图区（不会用写死的占位图）。</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== SEO ===== -->
    <div class="panel">
        <div class="panel-header" style="border-left: 4px solid #4A6CF7;">
            <h3>SEO 信息</h3>
        </div>
        <div class="panel-body">
            <div class="form-group">
                <label>SEO 标题</label>
                <input type="text" name="<?php echo e($psPrefix); ?>_seo_title" value="<?php echo $psSeoTitle; ?>"
                       placeholder="留空则使用页面名称 - 站点名">
                <div class="hint">显示在浏览器标题栏，建议 20-30 个字。</div>
            </div>
            <div class="form-group">
                <label>关键词</label>
                <input type="text" name="<?php echo e($psPrefix); ?>_seo_keywords" value="<?php echo $psSeoKw; ?>"
                       placeholder="多个关键词用英文逗号分隔">
            </div>
            <div class="form-group">
                <label>页面描述</label>
                <textarea name="<?php echo e($psPrefix); ?>_seo_description" rows="3"
                          placeholder="页面的简短描述，用于搜索引擎展示"><?php echo $psSeoDesc; ?></textarea>
            </div>
        </div>
    </div>

    <!-- ===== 模板 ===== -->
    <div class="panel">
        <div class="panel-header" style="border-left: 4px solid #722ed1;">
            <h3>页面模板</h3>
        </div>
        <div class="panel-body">
            <div class="form-group">
                <select name="<?php echo e($psPrefix); ?>_template" class="form-select" style="width:320px;">
                    <option value="">-- 默认（<?php echo e($psDefault); ?>） --</option>
                    <?php foreach ($psTemplates as $psTplVal => $psTplLabel): ?>
                    <option value="<?php echo e($psTplVal); ?>"<?php echo $psTpl === (string)$psTplVal ? ' selected' : ''; ?>>
                        <?php echo e($psTplLabel); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <div class="hint">只列出当前主题下的列表类模板；留空即用默认模板。</div>
            </div>
        </div>
    </div>

    <div class="form-group" style="text-align:center; margin-top:20px;">
        <button type="submit" class="btn btn-primary" style="padding:10px 40px; font-size:15px;">保存设置</button>
    </div>
</form>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }
.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 14px 20px; border-bottom: 1px solid #f0f0f0; background: #fafafa; }
.panel-header h3 { font-size: 15px; color: #333; margin: 0; }
.panel-body { padding: 20px; }
.settings-form .form-group { margin-bottom: 16px; }
.settings-form .form-group label { display: block; margin-bottom: 6px; font-size: 14px; color: #555; font-weight: 500; }
.settings-form .form-group input[type="text"],
.settings-form .form-group textarea,
.settings-form .form-group select {
    width: 100%; padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px;
    font-size: 14px; color: #333; font-family: inherit; box-sizing: border-box;
}
.settings-form .form-group input:focus,
.settings-form .form-group textarea:focus,
.settings-form .form-group select:focus {
    border-color: #4A6CF7; outline: none; box-shadow: 0 0 0 2px rgba(74,108,247,0.1);
}
.settings-form .form-group textarea { resize: vertical; }
.settings-form .form-group .hint { font-size: 12px; color: #999; margin-top: 4px; }
.settings-form .form-select { width: 100%; }

/* 封面图区域：与栏目表单 / 文章表单保持同一套缩略图布局 */
.thumb-layout { display: flex; gap: 16px; align-items: flex-start; }
.thumb-preview { width: 200px; min-height: 100px; border: 1px solid #e8e8e8; border-radius: 6px; background: #fff; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.thumb-preview img { max-height: 140px; max-width: 100%; object-fit: cover; }
.thumb-placeholder { font-size: 13px; color: #999; padding: 20px; }
.thumb-info { flex: 1; }
.thumb-info input { margin-bottom: 10px; }
.thumb-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.thumb-actions .btn { font-size: 13px; padding: 4px 12px; }
@media (max-width: 768px) {
    .thumb-layout { flex-direction: column; }
    .thumb-preview { width: 100%; }
}
</style>

<script><?php echo \qbcms\Core\MediaPicker::pickerJS(); ?></script>