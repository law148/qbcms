<?php
/**
 * 单页表单视图（创建/编辑共用）
 * 集成编辑器（通过 editor.php 统一加载）
 *
 * 接收变量：
 * @var string $action    create 或 edit
 * @var array  $page      编辑时为单页数据，创建时为空数组
 * @var array  $templates 可用模板列表（含 .html 后缀的文件名）
 * @var array  $admin     管理员信息
 */

if (!function_exists('page_val')) {
    function page_val($page, $key, $default = '') {
        return e($page[$key] ?? $default);
    }
}

$kePath = 'assets/kindeditor/';
$errorMsg = input('error', '', 'get');

$formAction = ($action === 'edit')
    ? admin_url('Page', 'edit', ['id' => $page['id'] ?? 0])
    : admin_url('Page', 'create');
?>

<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <h2><?php echo $action === 'edit' ? '编辑单页' : '添加单页'; ?></h2>
    <p class="page-desc"><?php echo $action === 'edit' ? '修改单页内容和设置' : '创建新的独立页面，如关于我们、联系我们等'; ?></p>
</div>

<form method="post" action="<?php echo $formAction; ?>" class="settings-form">

    <!-- ===== 基本信息 ===== -->
    <div class="panel">
        <div class="panel-header"><h3>基本信息</h3></div>
        <div class="panel-body">
            <div class="form-group">
                <label>单页名称 <span class="required">*</span></label>
                <input type="text" name="name" value="<?php echo page_val($page, 'name'); ?>"
                       placeholder="如：关于我们" required>
            </div>
            <div class="form-group">
                <label>单页别名 <span class="required">*</span></label>
                <input type="text" name="alias" value="<?php echo page_val($page, 'alias'); ?>"
                       placeholder="如：about-us（用于 URL 友好显示）" required>
                <div class="hint">英文或拼音，仅允许字母、数字和短横线。设置后访问地址为 /page/别名/</div>
            </div>
            <div class="form-group">
                <label>SEO 标题</label>
                <input type="text" name="seo_title" value="<?php echo page_val($page, 'seo_title'); ?>"
                       placeholder="自定义搜索引擎标题，留空则使用单页名称">
                <div class="hint">自定义 title 标签，留空则使用单页名称</div>
            </div>
            <div class="form-group">
                <label>关键词</label>
                <input type="text" name="keywords" value="<?php echo page_val($page, 'keywords'); ?>"
                       placeholder="多个关键词用英文逗号分隔">
            </div>
            <div class="form-group">
                <label>页面描述</label>
                <textarea name="description" rows="3"
                          placeholder="页面的简短描述，用于SEO和前台展示"><?php echo page_val($page, 'description'); ?></textarea>
            </div>
            <div class="form-group">
                <label>显示状态</label>
                <div class="checkbox-group">
                    <label>
                        <input type="checkbox" name="status" value="1"
                               <?php echo ($page['status'] ?? '1') == 1 ? 'checked' : ''; ?>>
                        显示该单页（取消勾选则前台隐藏）
                    </label>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== 封面图 ===== -->
    <div class="panel">
        <div class="panel-header"><h3>封面图</h3></div>
        <div class="panel-body">
            <div class="form-group">
                <div class="thumb-layout">
                    <div class="thumb-preview" id="page-thumb-preview">
                        <?php if (!empty($page['image'])): ?>
                        <img src="<?php echo e($page['image']); ?>" alt="封面图" style="max-height: 140px; max-width: 100%; object-fit: cover;">
                        <?php else: ?>
                        <div class="thumb-placeholder">暂无封面图</div>
                        <?php endif; ?>
                    </div>
                    <div class="thumb-info">
                        <input type="text" name="image" id="page-image" value="<?php echo page_val($page, 'image'); ?>" placeholder="图片 URL 或上传后自动填充" class="form-control">
                        <div class="thumb-actions">
                            <button type="button" class="btn btn-primary" id="page-thumb-upload">上传图片</button>
                            <button type="button" class="btn btn-primary" id="page-thumb-choose">从文件库选择</button>
                            <button type="button" class="btn btn-primary" id="page-thumb-clear">清空</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== 页面内容 ===== -->
    <div class="panel">
        <div class="panel-header"><h3>页面内容</h3></div>
        <div class="panel-body">
            <div class="form-group">
                <textarea name="content" id="page-content"><?php echo page_val($page, 'content'); ?></textarea>
            </div>
        </div>
    </div>

    <!-- ===== 模板设置 ===== -->
    <div class="panel">
        <div class="panel-header"><h3>模板设置</h3></div>
        <div class="panel-body">
            <div class="form-group">
                <label>单页模板</label>
                <select name="template" class="form-select">
                    <?php foreach ($templates as $tpl): ?>
                    <option value="<?php echo e($tpl); ?>"
                            <?php echo ($page['template'] ?? 'about.html') === $tpl ? 'selected' : ''; ?>>
                        <?php echo e($tpl); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <div class="hint">该单页使用的模板文件（从模板目录中自动读取）</div>
            </div>
        </div>
    </div>

    <!-- ===== 提交按钮 ===== -->
    <div class="form-actions">
        <button type="submit" class="btn btn-primary">
            <?php echo $action === 'edit' ? '保存修改' : '创建单页'; ?>
        </button>
        <a href="<?php echo admin_url('Page'); ?>" class="btn btn-default">返回列表</a>
    </div>

</form>

<style>
.page-header { margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 12px 20px; background: #fafafa; border-bottom: 1px solid #e8e8e8; }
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
    font-size: 14px; color: #333; font-family: inherit;
}
.settings-form .form-group input:focus,
.settings-form .form-group textarea:focus,
.settings-form .form-group select:focus {
    border-color: #4A6CF7; outline: none; box-shadow: 0 0 0 2px rgba(74,108,247,0.1);
}
.settings-form .form-group textarea { resize: vertical; }
.settings-form .form-group .hint { font-size: 12px; color: #999; margin-top: 4px; }

.settings-form .checkbox-group { padding-top: 4px; }
.settings-form .checkbox-group label { display: inline-flex; align-items: center; gap: 6px; font-weight: 400; cursor: pointer; }
.settings-form .checkbox-group input[type="checkbox"] { width: 16px; height: 16px; }

.form-actions { text-align: center; padding: 20px 0; }
.form-actions .btn { margin: 0 6px; }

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

<?php
// 正文编辑器按后台配置统一加载
$editorType = site_config('editor_type', 'ueditor');
if ($editorType !== 'kindeditor'):
    require __DIR__ . '/editor.php';
    editor_scripts();
?>
<script>
<?php editor_init('#page-content', ['height' => '500px']); ?>
</script>
<?php endif; ?>

<!-- 封面图上传仍使用 KindEditor 弹窗（后续可统一替换为原生文件选择器） -->
<link rel="stylesheet" href="<?php echo $kePath; ?>themes/default/default.css">
<script src="<?php echo $kePath; ?>kindeditor-all-min.js"></script>
<script src="<?php echo $kePath; ?>lang/zh-CN.js"></script>
<!-- 多图上传 HTML5 覆盖插件（替换内嵌 Flash/SWFUpload 实现） -->
<script src="<?php echo $kePath; ?>plugins/multiimage/multiimage.html5.js"></script>
<script>
<?php if ($editorType === 'kindeditor'): ?>
KindEditor.ready(function(K) {
    var editor = K.create('#page-content', {
        uploadJson: '<?php echo $kePath; ?>php/upload_json.php',
        fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
        allowFileManager: true,
        width: '100%',
        height: '500px',
        items: [
            'source', '|', 'undo', 'redo', '|', 'preview', 'print', 'template', 'code', 'cut', 'copy', 'paste',
            'plainpaste', 'wordpaste', '|', 'justifyleft', 'justifycenter', 'justifyright',
            'justifyfull', 'insertorderedlist', 'insertunorderedlist', 'indent', 'outdent', 'subscript',
            'superscript', 'clearhtml', 'quickformat', 'selectall', '|',
            'formatblock', 'fontname', 'fontsize', '|', 'forecolor', 'hilitecolor', 'bold',
            'italic', 'underline', 'strikethrough', 'lineheight', 'removeformat', '|',
            'image', 'multiimage', 'flash', 'media', 'insertfile', 'table', 'hr', 'emoticons',
            'baidumap', 'pagebreak', 'anchor', 'link', 'unlink', '|', 'fullscreen'
        ]
    });
});
<?php endif; ?>

// 封面图上传
KindEditor.ready(function(K) {
    K('#page-thumb-upload').click(function() {
        var editor = K.editor({
            uploadJson: '<?php echo $kePath; ?>php/upload_json.php?subdir=image&watermark=0',
            fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('image', function() {
            editor.plugin.imageDialog({
                showRemote: false,
                clickFn: function(url) {
                    K('#page-image').val(url);
                    K('#page-thumb-preview').html('<img src="' + url + '" alt="封面图" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });

    K('#page-thumb-choose').click(function() {
        var editor = K.editor({
            fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('filemanager', function() {
            editor.plugin.filemanagerDialog({
                viewType: 'VIEW',
                dirName: '',
                clickFn: function(url) {
                    K('#page-image').val(url);
                    K('#page-thumb-preview').html('<img src="' + url + '" alt="封面图" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });

    K('#page-thumb-clear').click(function() {
        K('#page-image').val('');
        K('#page-thumb-preview').html('<div class="thumb-placeholder">暂无封面图</div>');
    });
});
</script>
