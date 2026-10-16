<?php
/**
 * 专题表单视图（创建/编辑共用）
 *
 * 接收变量：
 * @var string $action    create 或 edit
 * @var array  $topic     编辑时为专题数据，创建时为空数组
 * @var array  $templates 可用模板列表
 * @var array  $admin     管理员信息
 */

if (!function_exists('topic_val')) {
    function topic_val($topic, $key, $default = '') {
        return e($topic[$key] ?? $default);
    }
}

$kePath = 'assets/kindeditor/';
$errorMsg = input('error', '', 'get');

$formAction = ($action === 'edit')
    ? admin_url('Topic', 'edit', ['id' => $topic['id'] ?? 0])
    : admin_url('Topic', 'create');
?>

<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <h2><?php echo $action === 'edit' ? '编辑专题' : '添加专题'; ?></h2>
    <p class="page-desc"><?php echo $action === 'edit' ? '修改专题信息和封面图' : '创建新专题，用于聚合相关文章'; ?></p>
</div>

<form method="post" action="<?php echo $formAction; ?>" class="settings-form">

    <!-- ===== 基本信息 ===== -->
    <div class="panel">
        <div class="panel-header"><h3>基本信息</h3></div>
        <div class="panel-body">
            <div class="form-group">
                <label>专题标题 <span class="required">*</span></label>
                <input type="text" name="title" value="<?php echo topic_val($topic, 'title'); ?>"
                       placeholder="如：qbcms 使用教程" required>
            </div>
            <div class="form-group">
                <label>专题别名</label>
                <input type="text" name="alias" value="<?php echo topic_val($topic, 'alias'); ?>"
                       placeholder="如：tutorials（用于 URL 友好显示，留空则使用 ID）">
                <div class="hint">英文或拼音，仅允许字母、数字和短横线。设置后访问地址为 /topic/别名/</div>
            </div>
            <div class="form-group">
                <label>SEO 标题</label>
                <input type="text" name="seo_title" value="<?php echo topic_val($topic, 'seo_title'); ?>"
                       placeholder="自定义搜索引擎标题，留空则使用专题标题">
                <div class="hint">自定义 title 标签，留空则使用专题标题</div>
            </div>
            <div class="form-group">
                <label>关键词</label>
                <input type="text" name="keywords" value="<?php echo topic_val($topic, 'keywords'); ?>"
                       placeholder="多个关键词用英文逗号分隔">
            </div>
            <div class="form-group">
                <label>专题描述</label>
                <textarea name="description" rows="3"
                          placeholder="专题的简短描述，用于前台展示"><?php echo topic_val($topic, 'description'); ?></textarea>
            </div>
            <div class="form-group">
                <label>排序值</label>
                <input type="number" name="sort" value="<?php echo topic_val($topic, 'sort', '0'); ?>"
                       min="0" placeholder="0">
                <div class="hint">数字越小排序越靠前</div>
            </div>
            <div class="form-group">
                <label>显示状态</label>
                <div class="checkbox-group">
                    <label>
                        <input type="checkbox" name="status" value="1"
                               <?php echo ($topic['status'] ?? '1') == 1 ? 'checked' : ''; ?>>
                        显示该专题（取消勾选则前台隐藏）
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
                    <div class="thumb-preview" id="topic-thumb-preview">
                        <?php if (!empty($topic['image'])): ?>
                        <img src="<?php echo e($topic['image']); ?>" alt="封面图" style="max-height: 140px; max-width: 100%; object-fit: cover;">
                        <?php else: ?>
                        <div class="thumb-placeholder">暂无封面图</div>
                        <?php endif; ?>
                    </div>
                    <div class="thumb-info">
                        <input type="text" name="image" id="topic-image" value="<?php echo topic_val($topic, 'image'); ?>" placeholder="图片 URL 或上传后自动填充" class="form-control">
                        <div class="thumb-actions">
                            <button type="button" class="btn btn-primary" id="topic-thumb-upload">上传图片</button>
                            <button type="button" class="btn btn-primary" id="topic-thumb-choose">从文件库选择</button>
                            <button type="button" class="btn btn-primary" id="topic-thumb-clear">清空</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== 模板设置 ===== -->
    <div class="panel">
        <div class="panel-header"><h3>模板设置</h3></div>
        <div class="panel-body">
            <div class="form-group">
                <label>专题详情页模板</label>
                <select name="template" class="form-select">
                    <option value="">-- 使用默认模板(topic.html) --</option>
                    <?php foreach ($templates as $tplName): ?>
                    <option value="<?php echo e($tplName); ?>"
                            <?php echo ($topic['template'] ?? '') === $tplName ? 'selected' : ''; ?>>
                        <?php echo e($tplName); ?>.html
                    </option>
                    <?php endforeach; ?>
                </select>
                <div class="hint">该专题的详情页使用的模板文件（用于展示该专题下的文章列表）</div>
            </div>
        </div>
    </div>

    <!-- ===== 提交按钮 ===== -->
    <div class="form-actions">
        <button type="submit" class="btn btn-primary">
            <?php echo $action === 'edit' ? '保存修改' : '创建专题'; ?>
        </button>
        <a href="<?php echo admin_url('Topic'); ?>" class="btn btn-default">返回列表</a>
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

<link rel="stylesheet" href="<?php echo $kePath; ?>themes/default/default.css">
<script src="<?php echo $kePath; ?>kindeditor-all-min.js"></script>
<script src="<?php echo $kePath; ?>lang/zh-CN.js"></script>
<script>
KindEditor.ready(function(K) {
    K('#topic-thumb-upload').click(function() {
        var editor = K.editor({
            uploadJson: '<?php echo $kePath; ?>php/upload_json.php?subdir=image&watermark=0',
            fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('image', function() {
            editor.plugin.imageDialog({
                showRemote: false,
                clickFn: function(url) {
                    K('#topic-image').val(url);
                    K('#topic-thumb-preview').html('<img src="' + url + '" alt="封面图" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });

    K('#topic-thumb-choose').click(function() {
        var editor = K.editor({
            fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
            allowFileManager: true
        });
        editor.loadPlugin('filemanager', function() {
            editor.plugin.filemanagerDialog({
                viewType: 'VIEW',
                dirName: '',
                clickFn: function(url) {
                    K('#topic-image').val(url);
                    K('#topic-thumb-preview').html('<img src="' + url + '" alt="封面图" style="max-height: 140px; max-width: 100%; object-fit: cover;">');
                    editor.hideDialog();
                }
            });
        });
    });

    K('#topic-thumb-clear').click(function() {
        K('#topic-image').val('');
        K('#topic-thumb-preview').html('<div class="thumb-placeholder">暂无封面图</div>');
    });
});
</script>
