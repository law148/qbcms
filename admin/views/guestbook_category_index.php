<?php
/**
 * 留言设置视图
 * 三段式布局：基本信息(SEO) → 封面图 → 模板选择，统一表单提交
 *
 * 接收变量：
 * @var array  $settings  留言板页面级设置 [guestbook_seo_title, guestbook_seo_keywords, ...]
 * @var array  $templates  可用模板列表
 * @var int    $success   成功标记 (3=页面设置保存)
 * @var array  $admin     管理员信息
 */

$kePath = 'assets/kindeditor/';

// 页面级设置值
$seoTitle  = e($settings['guestbook_seo_title'] ?? '');
$seoKw     = e($settings['guestbook_seo_keywords'] ?? '');
$seoDesc   = e($settings['guestbook_seo_description'] ?? '');
$gbImage   = e($settings['guestbook_image'] ?? '');
$gbTpl     = e($settings['guestbook_template'] ?? '');
?>

<?php if ($success === 3): ?>
<div class="alert alert-success"><strong>&#10003; 保存成功！</strong> 留言板页面设置已更新。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>留言设置</h2>
        <p class="page-desc">管理留言板 SEO 信息、封面图和模板</p>
    </div>
</div>

<form method="post" action="<?php echo admin_url('GuestbookCategory', 'saveSettings'); ?>" class="settings-form">

    <!-- ===== 第一段：基本信息（SEO） ===== -->
    <div class="panel">
        <div class="panel-header" style="border-left: 4px solid #4A6CF7;">
            <h3>基本信息</h3>
        </div>
        <div class="panel-body">
            <div class="form-group">
                <label>SEO 标题</label>
                <input type="text" name="guestbook_seo_title" value="<?php echo $seoTitle; ?>"
                       placeholder="留空则使用"留言板 - 站点名"">
                <div class="hint">显示在浏览器标题栏，建议 20-30 个字</div>
            </div>
            <div class="form-group">
                <label>关键词</label>
                <input type="text" name="guestbook_seo_keywords" value="<?php echo $seoKw; ?>"
                       placeholder="多个关键词用英文逗号分隔">
            </div>
            <div class="form-group">
                <label>页面描述</label>
                <textarea name="guestbook_seo_description" rows="3"
                          placeholder="留言板页面的简短描述，用于搜索引擎展示"><?php echo $seoDesc; ?></textarea>
            </div>
        </div>
    </div>

    <!-- ===== 第二段：封面图 ===== -->
    <div class="panel">
        <div class="panel-header" style="border-left: 4px solid #52c41a;">
            <h3>封面图</h3>
        </div>
        <div class="panel-body">
            <div class="form-group">
                <div class="thumb-layout">
                    <div class="thumb-preview" id="gb-thumb-preview">
                        <?php if (!empty($gbImage)): ?>
                        <img src="<?php echo $gbImage; ?>" alt="封面图" style="max-height: 140px; max-width: 100%; object-fit: cover;">
                        <?php else: ?>
                        <div class="thumb-placeholder">暂无封面图</div>
                        <?php endif; ?>
                    </div>
                    <div class="thumb-info">
                        <input type="text" name="guestbook_image" id="gb-image" value="<?php echo $gbImage; ?>" placeholder="图片 URL 或上传后自动填充" class="form-control">
                        <div class="thumb-actions">
                            <button type="button" class="btn btn-primary" id="gb-thumb-upload">上传图片</button>
                            <button type="button" class="btn btn-primary" id="gb-thumb-choose">从文件库选择</button>
                            <button type="button" class="btn btn-primary" id="gb-thumb-clear">清空</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== 第三段：模板选择 ===== -->
    <div class="panel">
        <div class="panel-header" style="border-left: 4px solid #722ed1;">
            <h3>模板选择</h3>
        </div>
        <div class="panel-body">
            <div class="form-group">
                <label>留言板页面模板</label>
                <select name="guestbook_template" class="form-select" style="width:300px;">
                    <option value="">-- 使用默认模板(guestbook.html) --</option>
                    <?php foreach ($templates as $tpl): ?>
                    <option value="<?php echo e($tpl); ?>"
                            <?php echo $gbTpl === e($tpl) ? 'selected' : ''; ?>>
                        <?php echo e($tpl); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <div class="hint">留言板前台页面使用的模板文件</div>
            </div>
        </div>
    </div>

    <!-- ===== 统一保存按钮 ===== -->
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
.settings-form .form-group .required { color: #ff4d4f; }
.settings-form .form-group input[type="text"],
.settings-form .form-group input[type="number"],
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

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }
.btn-primary { background: #4A6CF7; }

/* 封面图区域样式 */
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

/* 修复 KindEditor 弹窗外边框 */
.ke-dialog-content {
    border: 1px solid #999 !important;
    border-radius: 6px;
    box-shadow: 0 6px 24px rgba(0,0,0,0.18) !important;
}
.ke-dialog-header {
    border-radius: 6px 6px 0 0;
    background: #f5f5f5 !important;
    border-bottom: 1px solid #d0d0d0 !important;
    font-weight: 600;
}
.ke-dialog-footer {
    border-top: 1px solid #e0e0e0;
    padding: 8px 12px;
    background: #fafafa;
    border-radius: 0 0 6px 6px;
}
</style>

<link rel="stylesheet" href="<?php echo $kePath; ?>themes/default/default.css">
<script src="<?php echo $kePath; ?>kindeditor-all-min.js"></script>
<script src="<?php echo $kePath; ?>lang/zh-CN.js"></script>
<script>
KindEditor.ready(function(K) {
    // 封面图上传
    K('#gb-thumb-upload').click(function() {
        var editor = K.editor({
            uploadJson: '<?php echo $kePath; ?>php/upload_json.php?subdir=image&watermark=0',
            fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('image', function() {
            editor.plugin.imageDialog({
                showRemote: false,
                clickFn: function(url) {
                    K('#gb-image').val(url);
                    K('#gb-thumb-preview').html('<img src="' + url + '" alt="封面图" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });

    K('#gb-thumb-choose').click(function() {
        var editor = K.editor({
            fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('filemanager', function() {
            editor.plugin.filemanagerDialog({
                viewType: 'VIEW',
                dirName: '',
                clickFn: function(url) {
                    K('#gb-image').val(url);
                    K('#gb-thumb-preview').html('<img src="' + url + '" alt="封面图" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });

    K('#gb-thumb-clear').click(function() {
        K('#gb-image').val('');
        K('#gb-thumb-preview').html('<div class="thumb-placeholder">暂无封面图</div>');
    });
});
</script>
