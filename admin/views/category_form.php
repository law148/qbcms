<?php
/**
 * 栏目表单视图（创建/编辑共用）
 * 
 * 接收变量：
 * @var string $action     create 或 edit
 * @var array  $category   编辑时为栏目数据，创建时为空数组
 * @var array  $tree       栏目树（用于父级选择）
 * @var array  $templates  可用模板列表
 * @var array  $admin      管理员信息
 */

// 便捷取值
if (!function_exists('cat_val')) {
    function cat_val($category, $key, $default = '') {
        return e($category[$key] ?? $default);
    }
}

// KindEditor 资源路径
$kePath = 'assets/kindeditor/';

// 从 GET 获取预设 parent_id（从列表页"添加子栏"链接过来）
$preselectParent = (int)input('parent_id', 0, 'get');
$errorMsg = input('error', '', 'get');

// 父栏目选中值
$selectedParent = !empty($category) ? (int)($category['parent_id'] ?? 0) : $preselectParent;

// 表单提交地址
$formAction = ($action === 'edit') 
    ? admin_url('Category', 'edit', ['id' => $category['id'] ?? 0])
    : admin_url('Category', 'create');
?>

<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <h2><?php echo $action === 'edit' ? '编辑栏目' : '添加栏目'; ?></h2>
    <p class="page-desc"><?php echo $action === 'edit' ? '修改栏目信息和模板设置' : '创建新栏目，可设置父级栏目和绑定模板'; ?></p>
</div>

<form method="post" action="<?php echo $formAction; ?>" class="settings-form">

    <!-- ===== 基本信息 ===== -->
    <div class="panel">
        <div class="panel-header"><h3>基本信息</h3></div>
        <div class="panel-body">
            <div class="form-group">
                <label>栏目名称 <span class="required">*</span></label>
                <input type="text" name="name" value="<?php echo cat_val($category, 'name'); ?>" 
                       placeholder="如：新闻动态" required>
            </div>
            <div class="form-group">
                <label>父级栏目</label>
                <select name="parent_id" class="form-select">
                    <option value="0">-- 顶级栏目 --</option>
                    <?php foreach ($tree as $cat): ?>
                    <?php 
                    // 编辑时排除自身及其子栏目
                    $catId = (int)$cat['id'];
                    $isDisabled = '';
                    if ($action === 'edit' && $catId === (int)($category['id'] ?? 0)) {
                        $isDisabled = 'disabled';
                    }
                    ?>
                    <option value="<?php echo $catId; ?>" 
                            <?php echo $selectedParent === $catId ? 'selected' : ''; ?>
                            <?php echo $isDisabled; ?>>
                        <?php echo e($cat['level_prefix'] . $cat['name']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <div class="hint">选择父级栏目可创建子栏目，支持无限级嵌套</div>
            </div>
            <div class="form-row">
                <div class="form-group" style="flex: 2;">
                    <label>栏目别名</label>
                    <input type="text" name="alias" value="<?php echo cat_val($category, 'alias'); ?>" 
                           placeholder="如：news（用于 URL 友好显示）">
                    <div class="hint">英文或拼音，留空则使用栏目 ID</div>
                </div>
                <div class="form-group" style="flex: 1;">
                    <label>排序值</label>
                    <input type="number" name="sort_order" value="<?php echo cat_val($category, 'sort_order', '0'); ?>" 
                           min="0">
                    <div class="hint">数字越小排序越靠前</div>
                </div>
            </div>

            <!-- 栏目图片 -->
            <div class="form-group">
                <label>栏目图片</label>
                <div class="thumb-layout">
                    <div class="thumb-preview" id="cat-thumb-preview">
                        <?php if (!empty($category['image'])): ?>
                        <img src="<?php echo e($category['image']); ?>" alt="栏目图片" style="max-height: 140px; max-width: 100%; object-fit: cover;">
                        <?php else: ?>
                        <div class="thumb-placeholder">暂无图片</div>
                        <?php endif; ?>
                    </div>
                    <div class="thumb-info">
                        <input type="text" name="image" id="cat-image" value="<?php echo cat_val($category, 'image'); ?>" placeholder="图片 URL 或上传后自动填充" class="form-control">
                        <div class="thumb-actions">
                            <button type="button" class="btn btn-primary" id="cat-thumb-upload">上传图片</button>
                            <button type="button" class="btn btn-primary" id="cat-thumb-choose">从文件库选择</button>
                            <button type="button" class="btn btn-primary" id="cat-thumb-clear">清空</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="form-group">
                <label>SEO 标题</label>
                <input type="text" name="seo_title" value="<?php echo cat_val($category, 'seo_title'); ?>"
                       placeholder="自定义搜索引擎标题，留空则使用栏目名称">
                <div class="hint">自定义 title 标签，留空则使用栏目名称</div>
            </div>
            <div class="form-group">
                <label>关键词</label>
                <input type="text" name="keywords" value="<?php echo cat_val($category, 'keywords'); ?>"
                       placeholder="多个关键词用英文逗号分隔">
            </div>
            <div class="form-group">
                <label>栏目描述</label>
                <textarea name="description" rows="2" 
                          placeholder="栏目的详细描述，可用于 SEO"><?php echo cat_val($category, 'description'); ?></textarea>
            </div>
            <div class="form-group">
                <label>显示状态</label>
                <div class="checkbox-group">
                    <label>
                        <input type="hidden" name="is_visible" value="0">
                        <input type="checkbox" name="is_visible" value="1" 
                               <?php echo ($category['is_visible'] ?? 1) == 1 ? 'checked' : ''; ?>>
                        显示该栏目（取消勾选则前台隐藏）
                    </label>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== 模板设置 ===== -->
    <div class="panel">
        <div class="panel-header"><h3>模板设置</h3></div>
        <div class="panel-body">
            <div class="form-row">
                <div class="form-group">
                    <label>列表页模板</label>
                    <select name="template" class="form-select">
                        <option value="">-- 使用默认模板(list.html) --</option>
                        <?php foreach ($templates as $tplName): ?>
                        <option value="<?php echo e($tplName); ?>" 
                                <?php echo ($category['template'] ?? '') === $tplName ? 'selected' : ''; ?>>
                            <?php echo e($tplName); ?>.html
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="hint">该栏目的列表页使用的模板文件</div>
                </div>
                <div class="form-group">
                    <label>文章页模板</label>
                    <select name="article_template" class="form-select">
                        <option value="">-- 使用默认模板(article.html) --</option>
                        <?php foreach ($templates as $tplName): ?>
                        <option value="<?php echo e($tplName); ?>" 
                                <?php echo ($category['article_template'] ?? '') === $tplName ? 'selected' : ''; ?>>
                            <?php echo e($tplName); ?>.html
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="hint">该栏目下文章详情页使用的模板文件</div>
                </div>
            </div>
            <div class="info-box">
                模板文件统一放置在 <code>template/<?php echo DEFAULT_TEMPLATE; ?>/</code> 目录下。
                如果没有可选模板，请先在模板目录中创建 .html 文件。
            </div>
        </div>
    </div>

    <!-- ===== 提交按钮 ===== -->
    <div class="form-actions">
        <button type="submit" class="btn btn-primary">
            <?php echo $action === 'edit' ? '保存修改' : '创建栏目'; ?>
        </button>
        <a href="<?php echo admin_url('Category'); ?>" class="btn btn-default">返回列表</a>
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

/* 限制在 .settings-form 内，避免覆盖 KindEditor 弹窗样式 */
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

.form-row { display: flex; gap: 16px; }
.form-row .form-group { flex: 1; }

.settings-form .checkbox-group { padding-top: 4px; }
.settings-form .checkbox-group label { display: inline-flex; align-items: center; gap: 6px; font-weight: 400; cursor: pointer; }
.settings-form .checkbox-group input[type="checkbox"] { width: 16px; height: 16px; }

.info-box { background: #f0f7ff; border: 1px solid #d0e3ff; padding: 12px 16px; border-radius: 4px; font-size: 13px; color: #555; margin-top: 12px; }
.info-box code { background: #e8f0fe; padding: 1px 6px; border-radius: 3px; font-family: Consolas, monospace; color: #4A6CF7; }

.form-actions { text-align: center; padding: 20px 0; }
.form-actions .btn { margin: 0 6px; }

@media (max-width: 768px) { .form-row { flex-direction: column; gap: 0; } }

/* 栏目图片区域样式 */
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

/* 修复 KindEditor 弹窗外边框不明显 */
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

<!-- K.editor() 不会自动加载主题 CSS，需手动引入 -->
<link rel="stylesheet" href="<?php echo $kePath; ?>themes/default/default.css">

<!-- ===== 栏目图片上传（KindEditor） ===== -->
<script src="<?php echo $kePath; ?>kindeditor-all-min.js"></script>
<script src="<?php echo $kePath; ?>lang/zh-CN.js"></script>
<script>
KindEditor.ready(function(K) {
    // 上传按钮
    K('#cat-thumb-upload').click(function() {
        var editor = K.editor({
            uploadJson: '<?php echo $kePath; ?>php/upload_json.php?subdir=image&watermark=0',
            fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('image', function() {
            editor.plugin.imageDialog({
                showRemote: false,
                clickFn: function(url) {
                    K('#cat-image').val(url);
                    K('#cat-thumb-preview').html('<img src="' + url + '" alt="栏目图片" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });

    // 从文件库选择
    K('#cat-thumb-choose').click(function() {
        var editor = K.editor({
            fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('filemanager', function() {
            editor.plugin.filemanagerDialog({
                viewType: 'VIEW',
                dirName: '',
                clickFn: function(url) {
                    K('#cat-image').val(url);
                    K('#cat-thumb-preview').html('<img src="' + url + '" alt="栏目图片" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });

    // 清空按钮
    K('#cat-thumb-clear').click(function() {
        K('#cat-image').val('');
        K('#cat-thumb-preview').html('<div class="thumb-placeholder">暂无图片</div>');
    });
});
</script>