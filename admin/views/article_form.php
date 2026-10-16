<?php
/**
 * 文章表单视图（创建/编辑共用）
 * 集成编辑器（通过 editor.php 统一加载）
 *
 * 接收变量：
 * @var string $action   create 或 edit
 * @var array  $article  编辑时为文章数据，创建时为空数组
 * @var array  $tree     栏目树（用于栏目选择）
 * @var int    $cid      预选栏目 ID
 * @var array  $topics   专题列表
 * @var string $tagNames 标签名称字符串
 * @var array  $admin    管理员信息
 */

if (!function_exists('art_val')) {
    function art_val($article, $key, $default = '') {
        return e($article[$key] ?? $default);
    }
}

// 缩略图上传仍使用 KindEditor 弹窗（兼容现有图片选择器）
$kePath = 'assets/kindeditor/';

// 表单提交地址
$formAction = ($action === 'edit')
    ? admin_url('Article', 'edit', ['id' => $article['id'] ?? 0])
    : admin_url('Article', 'create');

// 栏目预选
$selectedCid = !empty($article) ? (int)($article['category_id'] ?? 0) : $cid;

$errorMsg = input('error', '', 'get');
?>

<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <h2><?php echo $action === 'edit' ? '编辑文章' : '发表文章'; ?></h2>
    <p class="page-desc"><?php echo $action === 'edit' ? '修改文章内容和设置' : '撰写新文章'; ?></p>
</div>

<form method="post" action="<?php echo $formAction; ?>" class="article-form" id="articleForm">

    <!-- ===== 文章信息 ===== -->
    <div class="panel">
        <div class="panel-body">
            <!-- 标题 -->
            <div class="af-line">
                <label class="af-label">标题 <span class="af-star">*</span></label>
                <div class="af-input-wrap">
                    <input type="text" name="title" id="title"
                           value="<?php echo art_val($article, 'title'); ?>"
                           placeholder="请输入文章标题" required>
                </div>
                <span class="af-hint">必填</span>
            </div>

            <!-- 副标题 -->
            <div class="af-line">
                <label class="af-label">副标题</label>
                <div class="af-input-wrap">
                    <input type="text" name="subtitle"
                           value="<?php echo art_val($article, 'subtitle'); ?>"
                           placeholder="可选，文章的副标题">
                </div>
                <span class="af-hint">选填</span>
            </div>

            <!-- 所属栏目 + 所属专题 -->
            <div class="af-line duo">
                <div class="af-item">
                    <label class="af-label">所属栏目 <span class="af-star">*</span></label>
                    <div class="af-input-wrap">
                        <select name="category_id" required>
                            <option value="">-- 请选择栏目 --</option>
                            <?php foreach ($tree as $cat): ?>
                            <option value="<?php echo (int)$cat['id']; ?>"
                                    <?php echo $selectedCid === (int)$cat['id'] ? 'selected' : ''; ?>>
                                <?php echo e($cat['level_prefix'] . $cat['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <span class="af-hint">必选</span>
                </div>
                <div class="af-item">
                    <label class="af-label">所属专题</label>
                    <div class="af-input-wrap">
                        <select name="topic_id">
                            <option value="0">不关联专题</option>
                            <?php if (!empty($topics)): ?>
                                <?php foreach ($topics as $topic): ?>
                                <option value="<?php echo (int)$topic['id']; ?>"
                                        <?php echo (int)($article['topic_id'] ?? 0) === (int)$topic['id'] ? 'selected' : ''; ?>>
                                    <?php echo e($topic['title']); ?>
                                </option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                    </div>
                    <span class="af-hint">可选</span>
                </div>
            </div>

            <!-- SEO 标题 -->
            <div class="af-line">
                <label class="af-label">SEO 标题</label>
                <div class="af-input-wrap">
                    <input type="text" name="seo_title"
                           value="<?php echo art_val($article, 'seo_title'); ?>"
                           placeholder="自定义搜索引擎标题，留空则使用文章标题">
                </div>
                <span class="af-hint">自定义 title 标签，留空则使用文章标题</span>
            </div>

            <!-- 关键词 -->
            <div class="af-line">
                <label class="af-label">关键词</label>
                <div class="af-input-wrap">
                    <input type="text" name="keywords"
                           value="<?php echo art_val($article, 'keywords'); ?>"
                           placeholder="多个关键词用逗号隔开">
                </div>
                <span class="af-hint">多个关键词，以逗号隔开</span>
            </div>

            <!-- 摘要 -->
            <div class="af-line">
                <label class="af-label">摘要</label>
                <div class="af-input-wrap">
                    <textarea name="description" rows="4"
                              placeholder="文章摘要，留空时自动从正文截取"><?php echo art_val($article, 'description'); ?></textarea>
                </div>
                <span class="af-hint">如不填写，系统自动选取内容前200字</span>
            </div>
        </div>
    </div>

    <!-- ===== 缩略图 ===== -->
    <div class="panel">
        <div class="panel-body" style="padding: 15px 20px;">
            <div class="af-thumb-row">
                <span class="af-thumb-label">缩略图</span>
                <div class="af-thumb-box" id="thumb-preview">
                    <?php if (!empty($article['thumb'])): ?>
                    <img src="<?php echo e($article['thumb']); ?>" alt="缩略图">
                    <?php else: ?>
                    <span class="af-thumb-text">图片</span>
                    <?php endif; ?>
                </div>
                <div class="af-thumb-actions">
                    <button type="button" id="thumb-upload" class="btn btn-sm">上传图片</button>
                    <button type="button" id="thumb-choose" class="btn btn-sm">从文件库选择</button>
                    <button type="button" id="thumb-clear" class="btn btn-sm btn-danger">清除</button>
                </div>
                <input type="hidden" name="thumb" id="thumb"
                       value="<?php echo art_val($article, 'thumb'); ?>">
            </div>
        </div>
    </div>

    <!-- ===== 正文内容 ===== -->
    <div class="panel">
        <div class="panel-body" style="padding: 0;">
            <textarea name="content" id="content"><?php echo art_val($article, 'content'); ?></textarea>
        </div>
    </div>

    <!-- ===== 发布设置 ===== -->
    <div class="panel">
        <div class="panel-body">
            <!-- 作者 + 来源 + 发布时间 -->
            <div class="af-line trio">
                <div class="af-item">
                    <label class="af-label">作者</label>
                    <div class="af-input-wrap">
                        <input type="text" name="author"
                               value="<?php echo art_val($article, 'author'); ?>"
                               placeholder="文章作者">
                    </div>
                </div>
                <div class="af-item">
                    <label class="af-label">来源</label>
                    <div class="af-input-wrap">
                        <input type="text" name="source"
                               value="<?php echo art_val($article, 'source'); ?>"
                               placeholder="如：本站原创">
                    </div>
                </div>
                <div class="af-item">
                    <label class="af-label">发布时间</label>
                    <div class="af-input-wrap">
                        <input type="text" name="publish_time"
                               value="<?php echo isset($article['publish_time']) && $article['publish_time'] > 0 ? date('Y-m-d H:i:s', $article['publish_time']) : date('Y-m-d H:i:s'); ?>"
                               placeholder="YYYY-MM-DD HH:MM:SS">
                    </div>
                </div>
            </div>

            <!-- 排序值 + 文章属性 + 发布状态 -->
            <div class="af-line trio">
                <div class="af-item">
                    <label class="af-label">排序值</label>
                    <div class="af-input-wrap">
                        <input type="number" name="sort_order"
                               value="<?php echo art_val($article, 'sort_order', '0'); ?>"
                               min="0" placeholder="数字越大越靠前">
                    </div>
                </div>
                <div class="af-item">
                    <label class="af-label">文章属性</label>
                    <div class="af-input-wrap">
                        <?php
                        // 回显：优先取 is_top/is_recommend，兼容老数据按 type 位运算回显（1=置顶位，2=推荐位）
                        $isTop = (int)($article['is_top'] ?? 0) ?: ((int)($article['type'] ?? 0) & 1);
                        $isRec = (int)($article['is_recommend'] ?? 0) ?: (((int)($article['type'] ?? 0) & 2) ? 1 : 0);
                        ?>
                        <label class="af-check"><input type="checkbox" name="is_top" value="1" <?php echo $isTop ? 'checked' : ''; ?>> 置顶</label>
                        <label class="af-check"><input type="checkbox" name="is_recommend" value="1" <?php echo $isRec ? 'checked' : ''; ?>> 推荐</label>
                    </div>
                </div>
                <div class="af-item">
                    <label class="af-label">发布状态</label>
                    <div class="af-input-wrap">
                        <select name="status">
                            <option value="1" <?php echo ($article['status'] ?? '1') == 1 ? 'selected' : ''; ?>>已发布</option>
                            <option value="0" <?php echo ($article['status'] ?? '1') == 0 ? 'selected' : ''; ?>>草稿</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- 会员权限 -->
            <div class="af-line">
                <label class="af-label">会员权限</label>
                <div class="af-input-wrap">
                    <select name="member_only">
                        <option value="0" <?php echo ($article['member_only'] ?? '0') == 0 ? 'selected' : ''; ?>>公开访问</option>
                        <option value="1" <?php echo ($article['member_only'] ?? '0') == 1 ? 'selected' : ''; ?>>仅限会员阅读</option>
                    </select>
                </div>
                <span class="af-hint">设为「仅限会员」后静态页正文留空，需登录后 AJAX 加载</span>
            </div>

            <!-- 文章tags -->
            <div class="af-line">
                <label class="af-label">文章标签</label>
                <div class="af-input-wrap">
                    <input type="text" name="tags" id="tags-input"
                           value="<?php echo e($tagNames ?? ''); ?>"
                           placeholder="多个标签用逗号分隔，如：模板,标签,函数"
                           autocomplete="off">
                </div>
                <span class="af-hint">多个标签用英文逗号或中文逗号分隔</span>
                <div id="tags-suggestions" class="tags-suggestions" style="display:none;"></div>
            </div>
        </div>
    </div>

    <!-- ===== 底部按钮 ===== -->
    <div class="form-actions">
        <button type="submit" class="btn btn-primary" id="btn-submit">
            <?php echo $action === 'edit' ? '保存编辑' : '保存发布'; ?>
        </button>
        <?php if ($action === 'create'): ?>
        <button type="submit" name="status" value="0" class="btn btn-secondary" id="btn-draft">存为草稿</button>
        <?php endif; ?>
        <a href="<?php echo admin_url('Article'); ?>" class="btn btn-default">取消返回</a>
    </div>

</form>

<?php
// 根据后台配置加载对应富文本编辑器（正文编辑器）
$editorType = site_config('editor_type', 'ueditor');
if ($editorType !== 'kindeditor'):
    require __DIR__ . '/editor.php';
    editor_scripts();
?>
<script>
<?php editor_init('#content', ['height' => '400px']); ?>
</script>
<?php endif; ?>

<!-- 缩略图上传仍使用 KindEditor（后续可统一替换为原生文件选择器） -->
<link rel="stylesheet" href="<?php echo $kePath; ?>themes/default/default.css">
<script src="<?php echo $kePath; ?>kindeditor-all-min.js"></script>
<script src="<?php echo $kePath; ?>lang/zh-CN.js"></script>
<!-- 多图上传 HTML5 覆盖插件（替换内嵌 Flash/SWFUpload 实现） -->
<script src="<?php echo $kePath; ?>plugins/multiimage/multiimage.html5.js"></script>
<script>
KindEditor.ready(function(K) {
<?php if ($editorType === 'kindeditor'): ?>
    // 内容编辑器
    var editor = K.create('textarea[name="content"]', {
        width: '100%',
        height: '400px',
        uploadJson: '<?php echo $kePath; ?>php/upload_json.php',
        fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
        allowFileManager: true,
        filterMode: false,
        items: [
            'source', '|', 'undo', 'redo', '|', 'preview', 'print', 'template', 'code', 'cut', 'copy', 'paste',
            'plainpaste', 'wordpaste', '|', 'justifyleft', 'justifycenter', 'justifyright',
            'justifyfull', 'insertorderedlist', 'insertunorderedlist', 'indent', 'outdent', 'subscript',
            'superscript', 'clearhtml', 'quickformat', 'selectall', '|',
            'formatblock', 'fontname', 'fontsize', '|', 'forecolor', 'hilitecolor', 'bold',
            'italic', 'underline', 'strikethrough', 'lineheight', 'removeformat', '|',
            'image', 'multiimage', 'flash', 'media', 'insertfile', 'table', 'hr', 'emoticons',
            'baidumap', 'pagebreak', 'anchor', 'link', 'unlink', '|', 'fullscreen'
        ],
        afterChange: function() { this.sync(); },
        afterBlur: function() { this.sync(); }
    });
<?php endif; ?>

    // 缩略图上传
    K('#thumb-upload').click(function() {
        var uploadEditor = K.editor({
            uploadJson: '<?php echo $kePath; ?>php/upload_json.php',
            fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
            allowFileManager: true
        });
        uploadEditor.loadPlugin('image', function() {
            uploadEditor.plugin.imageDialog({
                imageUrl: K('#thumb').val(),
                clickFn: function(url, title, width, height, border, align) {
                    K('#thumb').val(url);
                    K('#thumb-preview').html('<img src="' + url + '" alt="thumb">');
                    uploadEditor.hideDialog();
                }
            });
        });
    });

    // 从文件库选择缩略图
    K('#thumb-choose').click(function() {
        var fmEditor = K.editor({
            fileManagerJson: '<?php echo $kePath; ?>php/file_manager_json.php',
            allowFileManager: true
        });
        fmEditor.loadPlugin('filemanager', function() {
            fmEditor.plugin.filemanagerDialog({
                viewType: 'VIEW',
                dirName: 'image',
                clickFn: function(url, title) {
                    K('#thumb').val(url);
                    K('#thumb-preview').html('<img src="' + url + '" alt="thumb">');
                    fmEditor.hideDialog();
                }
            });
        });
    });

    // 清除缩略图
    K('#thumb-clear').click(function() {
        K('#thumb').val('');
        K('#thumb-preview').html('<span class="af-thumb-text">图片</span>');
    });
});
</script>

<script>
// 草稿按钮处理（与编辑器无关，独立运行）
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('button[name="status"]').forEach(function(btn) {
        if (btn.value === '0') {
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                var statusSelect = document.querySelector('select[name="status"]');
                if (statusSelect) statusSelect.value = '0';
                document.getElementById('articleForm').submit();
            });
        }
    });
});
</script>

<style>
/* ===== 页面标题 ===== */
.page-header { margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }
.alert { padding: 10px 16px; border-radius: 4px; margin-bottom: 16px; font-size: 13px; }
.alert-error { background: #fef2f2; border: 1px solid #fecaca; color: #dc2626; }

/* ===== 面板 ===== */
.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 4px; margin-bottom: 16px; }
.panel-body { padding: 20px; }

/* ===== 表单行 ===== */
.af-line { display: flex; align-items: center; gap: 12px; margin-bottom: 16px; }
.af-line:last-child { margin-bottom: 0; }

.af-line .af-label {
    width: 80px;
    flex-shrink: 0;
    font-size: 14px;
    color: #555;
    white-space: nowrap;
    text-align: right;
}
.af-line .af-input-wrap { flex: 1; min-width: 0; }
.af-line .af-hint {
    font-size: 12px;
    color: #999;
    white-space: normal;
    width: 200px;
    text-align: left;
}
.af-star { color: #ff4d4f; }

/* ===== 双列行 ===== */
.af-line.duo { gap: 12px; }
.af-line.duo .af-item {
    display: flex;
    align-items: center;
    gap: 12px;
    flex: 1;
    min-width: 0;
}
.af-line.duo .af-item .af-label {
    width: 80px;
    text-align: right;
}
.af-line.duo .af-item .af-input-wrap { flex: 1; min-width: 0; }
.af-line.duo .af-item .af-hint { font-size: 12px; color: #999; white-space: nowrap; }

/* ===== 三列行 ===== */
.af-line.trio { gap: 20px; }
.af-line.trio .af-item {
    display: flex;
    align-items: center;
    gap: 10px;
    flex: 1;
    min-width: 0;
}
.af-line.trio .af-item .af-label {
    width: 56px;
    text-align: right;
    font-size: 13px;
}
.af-line.trio .af-item .af-input-wrap { flex: 1; min-width: 0; }

/* ===== 文章属性复选框 ===== */
.af-check {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    margin-right: 18px;
    font-size: 13px;
    color: #333;
    cursor: pointer;
    user-select: none;
    white-space: nowrap;
}
.af-check input[type="checkbox"] {
    width: 15px;
    height: 15px;
    accent-color: #4A6CF7;
    margin: 0;
}

/* ===== 输入框样式 ===== */
.af-input-wrap input[type="text"],
.af-input-wrap input[type="url"],
.af-input-wrap input[type="email"],
.af-input-wrap input[type="number"],
.af-input-wrap textarea,
.af-input-wrap select {
    width: 100%;
    padding: 7px 10px;
    border: 1px solid #d9d9d9;
    border-radius: 2px;
    font-size: 13px;
    color: #333;
    font-family: inherit;
    background: #fff;
    transition: border-color 0.2s, box-shadow 0.2s;
}
.af-input-wrap input:focus,
.af-input-wrap textarea:focus,
.af-input-wrap select:focus {
    border-color: #4A6CF7;
    outline: none;
    box-shadow: 0 0 0 2px rgba(74,108,247,0.1);
}
.af-input-wrap textarea { resize: vertical; }
.af-input-wrap select {
    padding-right: 28px;
    appearance: auto;
    -webkit-appearance: menulist;
}

/* ===== 摘要行特殊：标签与textarea顶部对齐 ===== */
.af-line:has(textarea) { align-items: flex-start; }
.af-line:has(textarea) .af-label { padding-top: 8px; }

/* ===== 缩略图区域 ===== */
.af-thumb-row {
    display: flex;
    align-items: center;
    gap: 16px;
}
.af-thumb-label {
    width: 80px;
    font-size: 14px;
    color: #555;
    text-align: right;
    flex-shrink: 0;
}
.af-thumb-box {
    width: 120px;
    height: 80px;
    border: 1px solid #d9d9d9;
    border-radius: 4px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #999;
    font-size: 13px;
    cursor: pointer;
    background: #fafafa;
    flex-shrink: 0;
    overflow: hidden;
    transition: border-color 0.2s;
}
.af-thumb-box:hover { border-color: #4A6CF7; }
.af-thumb-box img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.af-thumb-actions {
    display: flex;
    gap: 6px;
}

/* ===== 底部按钮 ===== */
.form-actions {
    text-align: center;
    padding: 20px 0 30px;
    display: flex;
    gap: 16px;
    justify-content: center;
}
.form-actions .btn {
    min-width: 100px;
}

/* ===== 标签补全 ===== */
.tags-suggestions {
    position: absolute;
    top: 100%;
    left: 92px;
    width: 250px;
    max-height: 200px;
    overflow-y: auto;
    background: #fff;
    border: 1px solid #d9d9d9;
    border-radius: 2px;
    box-shadow: 0 4px 12px rgba(0,0,0,0.12);
    z-index: 1000;
}
.tag-suggestion-item {
    padding: 7px 12px;
    font-size: 13px;
    color: #333;
    cursor: pointer;
    border-bottom: 1px solid #f0f0f0;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.tag-suggestion-item:hover {
    background: #f7f9fc;
    color: #4A6CF7;
}
.tag-suggestion-item:last-child { border-bottom: none; }

/* ===== 响应式 ===== */
@media (max-width: 768px) {
    .af-line, .af-line.duo, .af-line.trio { flex-direction: column; align-items: stretch; gap: 6px; }
    .af-line .af-label, .af-line.duo .af-item .af-label, .af-line.trio .af-item .af-label {
        width: auto; text-align: left;
    }
    .af-line .af-hint { white-space: normal; }
    .af-thumb-row { flex-wrap: wrap; }
    .af-thumb-label { width: auto; }
}
</style>
