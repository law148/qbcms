<?php
/**
 * tags列表视图
 *
 * 接收变量：
 * @var array $tags          当前页tags列表（含 id, name, count, create_time）
 * @var int   $total         tags总数
 * @var int   $totalPages    总页数
 * @var int   $page          当前页
 * @var int   $pageSize      每页条数
 * @var array $allTags       全部tags（合并面板使用，不受分页限制）
 * @var array $templates     可选模板列表 [key => name]
 * @var string $globalTemplate 当前全局模板
 * @var array $admin         管理员信息
 */

$saved   = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');

if (!function_exists('tag_page_url')) {
    function tag_page_url($page, $pageSize = 0) {
        $params = ['page' => $page];
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Tag', 'index', $params);
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>操作成功！</strong> tags信息已更新。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>删除成功！</strong> tags及其关联已删除（文章不受影响）。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>tags管理</h2>
        <p class="page-desc">管理文章tags，支持编辑、合并和删除。删除tags仅移除关联，不影响文章本身。共 <?php echo (int)$total; ?> 个tags。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Tag', 'settings'); ?>" class="btn btn-secondary">设置</a>
        <a href="<?php echo admin_url('Tag', 'create'); ?>" class="btn btn-primary">+ 添加tags</a>
    </div>
</div>

<!-- 批量提示 + 分页条数 -->
<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:12px;">
    <span style="font-size:13px;color:#999;">勾选tags后可使用批量删除，删除仅移除文章关联，不影响文章本身。</span>
    <div style="display:flex;align-items:center;gap:4px;font-size:13px;color:#666;">
        <label style="font-size:13px;color:#666;">每页</label>
        <select class="form-select-inline" onchange="location.href='<?php echo admin_url('Tag','index'); ?>&pageSize='+this.value">
            <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
            <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
            <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
            <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
        </select>
        <label style="font-size:13px;color:#666;">条</label>
    </div>
</div>

<!-- ===== tags列表 ===== -->
<div class="panel">
    <div class="panel-header">
        <h3>tags列表（共 <?php echo (int)$total; ?> 个）</h3>
    </div>
    <!-- 批量操作栏 -->
    <div class="batch-bar" id="batchBar" style="display:none;">
        <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
        <form method="post" action="<?php echo admin_url('Tag', 'batchDelete'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '删除');">
            <input type="hidden" name="ids" id="batchDeleteIds" value="">
            <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
        </form>
    </div>
    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 30px;"><input type="checkbox" id="checkAll" title="全选"></th>
                    <th style="width: 60px;">ID</th>
                    <th>tags名称</th>
                    <th style="width: 120px;">关联文章数</th>
                    <th style="width: 160px;">创建时间</th>
                    <th style="width: 180px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($tags)): ?>
                <tr>
                    <td colspan="6" style="text-align: center; padding: 40px; color: #999;">
                        暂无tags，点击右上角"添加tags"创建第一个tags
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($tags as $tag): ?>
                    <tr>
                        <td style="text-align: center;"><input type="checkbox" name="ids[]" value="<?php echo (int)$tag['id']; ?>" class="row-check"></td>
                        <td style="text-align: center;"><?php echo (int)$tag['id']; ?></td>
                        <td>
                            <span class="tag-name"><?php echo e($tag['name']); ?></span>
                        </td>
                        <td style="text-align: center;">
                            <?php $cnt = (int)$tag['count']; ?>
                            <span class="badge <?php echo $cnt > 0 ? 'badge-success' : 'badge-muted'; ?>"><?php echo $cnt; ?></span>
                        </td>
                        <td><?php echo !empty($tag['create_time']) ? date('Y-m-d H:i', $tag['create_time']) : '-'; ?></td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Tag', 'edit', ['id' => $tag['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Tag', 'delete', ['id' => $tag['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除tags「<?php echo e($tag['name']); ?>」吗？\n删除后该tags与文章的关联将全部移除，文章本身不受影响。');">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 分页 -->
<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php if ($page > 1): ?>
    <a href="<?php echo tag_page_url(1, $pageSize); ?>" class="page-link">首页</a>
    <a href="<?php echo tag_page_url($page - 1, $pageSize); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo tag_page_url($i, $pageSize); ?>"
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo tag_page_url($page + 1, $pageSize); ?>" class="page-link">下一页</a>
    <a href="<?php echo tag_page_url($totalPages, $pageSize); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<!-- ===== 合并tags ===== -->
<div class="panel" id="merge-panel">
    <div class="panel-header">
        <h3>合并tags</h3>
    </div>
    <div class="panel-body">
        <p class="merge-desc">将一个tags合并到另一个tags中。合并后源tags将被删除，其关联的文章自动转归目标tags。<strong>文章本身不受影响。</strong></p>
        <form method="post" action="<?php echo admin_url('Tag', 'merge'); ?>" id="merge-form" onsubmit="return validateMerge();">
            <div class="merge-row">
                <div class="merge-field">
                    <label>源tags（将被删除）</label>
                    <select name="source_id" id="source_id">
                        <option value="">-- 选择源tags --</option>
                        <?php foreach ($allTags as $tag): ?>
                        <option value="<?php echo (int)$tag['id']; ?>"><?php echo e($tag['name']); ?>（<?php echo (int)$tag['count']; ?>篇）</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="merge-arrow">&rarr;</div>
                <div class="merge-field">
                    <label>目标tags（保留并合并）</label>
                    <select name="target_id" id="target_id">
                        <option value="">-- 选择目标tags --</option>
                        <?php foreach ($allTags as $tag): ?>
                        <option value="<?php echo (int)$tag['id']; ?>"><?php echo e($tag['name']); ?>（<?php echo (int)$tag['count']; ?>篇）</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="merge-submit">
                    <button type="submit" class="btn btn-warning">合并</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- ===== 全局模板设置 ===== -->
<div class="panel" id="template-panel">
    <div class="panel-header">
        <h3>tags列表页模板</h3>
    </div>
    <div class="panel-body">
        <p class="template-desc">设置所有tags的文章列表页统一使用的模板文件。模板需位于 <code>template/default</code> 目录下，保存后对所有tags生效。</p>
        <form method="post" action="<?php echo admin_url('Tag', 'setGlobalTemplate'); ?>" id="template-form">
            <div class="template-row">
                <div class="template-field">
                    <label>选择模板</label>
                    <select name="global_template" class="template-select">
                        <option value="">-- 使用默认模板(tag_list.html) --</option>
                        <?php foreach ($templates as $tplName): ?>
                        <option value="<?php echo e($tplName); ?>"
                                <?php echo $globalTemplate === $tplName ? 'selected' : ''; ?>>
                            <?php echo e($tplName); ?>.html
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="template-submit">
                    <button type="submit" class="btn btn-primary">保存模板设置</button>
                </div>
            </div>
        </form>
    </div>
</div>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th {
    background: #fafafa; padding: 10px 12px; text-align: left;
    font-size: 13px; color: #666; font-weight: 500;
    border-bottom: 1px solid #e8e8e8;
}
.data-table td {
    padding: 10px 12px; font-size: 14px; color: #333;
    border-bottom: 1px solid #f0f0f0;
}
.data-table tbody tr:hover { background: #f7f9fc; }
.data-table .tag-name { font-weight: 500; }

.badge {
    display: inline-block; padding: 1px 8px; border-radius: 10px;
    font-size: 12px; font-weight: normal; line-height: 1.6;
}
.badge-success { background: #f0fff0; color: #52c41a; }
.badge-muted { background: #f5f5f5; color: #999; }

.btn-mini, .btn-danger-mini {
    display: inline-block; padding: 3px 10px; font-size: 12px;
    border-radius: 3px; text-decoration: none; margin-right: 4px;
    border: 1px solid #ddd; color: #555; background: #fff;
}
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.btn-batch {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 6px 14px;
    font-size: 13px;
    border-radius: 4px;
    border: 1px solid #ddd;
    background: #fff;
    color: #555;
    cursor: pointer;
    transition: all 0.2s;
}
.btn-batch:hover {
    opacity: 0.85;
}
.btn-batch-show {
    border-color: #b7eb8f;
    color: #389e0d;
    background: #f0fff0;
}
.btn-batch-hide {
    border-color: #ffd591;
    color: #d48806;
    background: #fffbe6;
}
.btn-batch-delete {
    border-color: #ffccc7;
    color: #cf1322;
    background: #fff2f0;
}

.td-actions { white-space: nowrap; }

/* 合并面板 */
.merge-desc { font-size: 13px; color: #666; margin-bottom: 16px; line-height: 1.6; }
.merge-row {
    display: flex; align-items: flex-end; gap: 16px; flex-wrap: wrap;
}
.merge-field { flex: 1; min-width: 200px; }
.merge-field label { display: block; margin-bottom: 6px; font-size: 13px; color: #555; font-weight: 500; }
.merge-field select {
    width: 100%; padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px;
    font-size: 14px; color: #333; background: #fff;
}
.merge-arrow { font-size: 24px; color: #999; padding-bottom: 8px; }
.merge-submit { padding-bottom: 0; }
.btn-warning {
    padding: 8px 20px; font-size: 14px; border-radius: 4px;
    background: #4A6CF7; border: 1px solid #4A6CF7; color: #fff;
    cursor: pointer; font-weight: 500;
}
.btn-warning:hover { background: #3B5AEC; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 12px 20px; background: #fafafa; border-bottom: 1px solid #e8e8e8; }
.panel-header h3 { font-size: 15px; color: #333; margin: 0; }
.panel-body { padding: 20px; }

/* 全局模板设置面板 */
.template-desc { font-size: 13px; color: #666; margin-bottom: 16px; line-height: 1.6; }
.template-desc code {
    background: #f5f5f5; padding: 1px 6px; border-radius: 3px;
    font-size: 12px; color: #d46b08; font-family: monospace;
}
.template-row { display: flex; align-items: flex-end; gap: 16px; flex-wrap: wrap; }
.template-field { flex: 1; min-width: 300px; }
.template-field label { display: block; margin-bottom: 6px; font-size: 13px; color: #555; font-weight: 500; }
.template-field select {
    width: 100%; padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px;
    font-size: 14px; color: #333; background: #fff;
}
.template-submit { padding-bottom: 0; }
.template-submit .btn-primary {
    padding: 8px 20px; font-size: 14px; border-radius: 4px;
    background: #4A6CF7; border: 1px solid #4A6CF7; color: #fff;
    cursor: pointer; font-weight: 500;
}
.template-submit .btn-primary:hover { background: #3B5AEC; }
</style>

<script>
function validateMerge() {
    var src = document.getElementById('source_id').value;
    var tgt = document.getElementById('target_id').value;
    if (!src || !tgt) {
        alert('请选择源tags和目标tags');
        return false;
    }
    if (src === tgt) {
        alert('源tags和目标tags不能相同');
        return false;
    }
    var srcText = document.getElementById('source_id').options[document.getElementById('source_id').selectedIndex].text;
    var tgtText = document.getElementById('target_id').options[document.getElementById('target_id').selectedIndex].text;
    return confirm('确定将「' + srcText + '」合并到「' + tgtText + '」吗？\n合并后源tags将被删除，其关联文章自动转归目标tags。');
}

// 批量操作：全选 / 行选 / 计数
(function() {
    var checkAll = document.getElementById('checkAll');
    var rowChecks = document.querySelectorAll('.row-check');
    var batchBar = document.getElementById('batchBar');
    var batchCount = document.getElementById('batchCount');
    var batchDeleteIds = document.getElementById('batchDeleteIds');

    function updateBatch() {
        var checked = [];
        rowChecks.forEach(function(cb) {
            if (cb.checked) checked.push(cb.value);
        });
        var ids = checked.join(',');
        if (batchDeleteIds) batchDeleteIds.value = ids;
        if (batchCount) batchCount.textContent = checked.length;
        if (batchBar) batchBar.style.display = checked.length > 0 ? 'flex' : 'none';
    }

    if (checkAll) {
        checkAll.addEventListener('change', function() {
            rowChecks.forEach(function(cb) {
                cb.checked = checkAll.checked;
            });
            updateBatch();
        });
    }

    rowChecks.forEach(function(cb) {
        cb.addEventListener('change', updateBatch);
    });

    window.confirmBatch = function(form, actionName) {
        var ids = form.querySelector('input[name="ids"]').value;
        if (!ids) {
            alert('请先选择要操作的条目');
            return false;
        }
        return confirm('确定要' + actionName + '选中的 ' + ids.split(',').length + ' 项吗？\n删除后tags与文章的关联将全部移除，文章本身不受影响。');
    };
})();
</script>
