<?php
/**
 * 友情链接列表视图
 *
 * @var array  $list
 * @var int    $total
 * @var int    $totalPages
 * @var int    $page
 * @var int    $pageSize
 * @var int    $groupId
 * @var int    $status
 * @var string $keyword
 * @var array  $groups
 * @var array  $admin
 */

$saved = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');

if (!function_exists('link_page_url')) {
    function link_page_url($page, $pageSize = 0) {
        $params = ['page' => $page];
        $gid = (int)input('gid', 0, 'get');
        $status = (int)input('status', -1, 'get');
        $keyword = trim((string)input('keyword', '', 'get'));
        if ($gid > 0) $params['gid'] = $gid;
        if ($status >= 0) $params['status'] = $status;
        if ($keyword !== '') $params['keyword'] = $keyword;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Link', 'index', $params);
    }
}

if (!function_exists('link_status_text')) {
    function link_status_text($s) {
        return $s == 1 ? '<span class="badge badge-success">已通过</span>' : '<span class="badge badge-muted">待审核</span>';
    }
}
if (!function_exists('link_type_text')) {
    function link_type_text($t) {
        return $t == 1 ? '图片链接' : '文字链接';
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>✓ 操作成功！</strong></div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong></div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>友情链接</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 条链接</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Link', 'create'); ?>" class="btn btn-primary">+ 添加链接</a>
        <a href="<?php echo admin_url('LinkGroup'); ?>" class="btn btn-secondary">分组管理</a>
    </div>
</div>

<!-- 筛选栏 -->
<div class="filter-bar">
    <form method="get" action="<?php echo admin_url('Link'); ?>">
        <input type="hidden" name="c" value="Link">
        <input type="hidden" name="a" value="index">
        <select name="gid" class="form-select-inline">
            <option value="0">-- 全部分组 --</option>
            <?php foreach ($groups as $g): ?>
            <option value="<?php echo (int)$g['id']; ?>" <?php echo $groupId === (int)$g['id'] ? 'selected' : ''; ?>>
                <?php echo e($g['name']); ?>
            </option>
            <?php endforeach; ?>
        </select>
        <select name="status" class="form-select-inline">
            <option value="-1" <?php echo $status === -1 ? 'selected' : ''; ?>>全部状态</option>
            <option value="0" <?php echo $status === 0 ? 'selected' : ''; ?>>待审核</option>
            <option value="1" <?php echo $status === 1 ? 'selected' : ''; ?>>已通过</option>
        </select>
        <input type="text" name="keyword" value="<?php echo e($keyword); ?>" placeholder="搜索名称/URL..." class="search-input">
        <button type="submit" class="btn btn-secondary">筛选</button>
        <?php if ($groupId > 0 || $status !== -1 || !empty($keyword)): ?>
        <a href="<?php echo admin_url('Link'); ?>" class="btn btn-link">重置</a>
        <?php endif; ?>
    </form>
    <div style="display:flex;align-items:center;gap:4px;font-size:13px;color:#666;">
        <label style="font-size:13px;color:#666;">每页</label>
        <select class="form-select-inline" onchange="location.href='<?php echo admin_url("Link","index",["gid"=>(int)$groupId,"status"=>(int)$status,"keyword"=>urlencode($keyword)]); ?>&pageSize='+this.value">
            <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
            <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
            <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
            <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
        </select>
        <label style="font-size:13px;color:#666;">条</label>
    </div>
</div>

<form method="post" action="<?php echo admin_url('Link', 'batch'); ?>" id="batchForm">
    <div class="panel">
        <!-- 批量操作栏（勾选后显示） -->
        <div class="batch-bar" id="batchBar" style="display:none;">
            <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
            <button type="submit" name="action" value="approve" class="btn-batch btn-batch-show" onclick="return confirmBatch('审核通过');">批量通过</button>
            <button type="submit" name="action" value="disable" class="btn-batch btn-batch-hide" onclick="return confirmBatch('禁用');">批量禁用</button>
            <button type="submit" name="action" value="delete" class="btn-batch btn-batch-delete" onclick="return confirmBatch('删除');">批量删除</button>
        </div>
        <div class="panel-body" style="padding: 0;">
            <table class="data-table" id="linkTable">
                <thead>
                    <tr>
                        <th style="width: 40px;"><input type="checkbox" id="checkAll"></th>
                        <th style="width: 60px;">排序</th>
                        <th style="width: 120px;">名称</th>
                        <th>URL</th>
                        <th style="width: 100px;">分组</th>
                        <th style="width: 80px;">类型</th>
                        <th style="width: 80px;">状态</th>
                        <th style="width: 140px;">时间</th>
                        <th style="width: 120px;">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($list)): ?>
                    <tr>
                        <td colspan="9" style="text-align: center; padding: 40px; color: #999;">
                            暂无链接
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach ($list as $row): ?>
                        <tr data-id="<?php echo (int)$row['id']; ?>">
                            <td style="text-align: center;"><input type="checkbox" name="ids[]" value="<?php echo (int)$row['id']; ?>" class="row-check"></td>
                            <td style="text-align: center;" class="sort-handle" style="cursor: move;">&#9776; <?php echo (int)$row['sort_order']; ?></td>
                            <td>
                                <?php if (!empty($row['logo']) && $row['type'] == 1): ?>
                                <img src="<?php echo e($row['logo']); ?>" alt="" style="max-width: 80px; max-height: 30px; display: block; margin-bottom: 4px;">
                                <?php endif; ?>
                                <?php echo e($row['name']); ?>
                            </td>
                            <td><a href="<?php echo e($row['url']); ?>" target="_blank" class="link-url"><?php echo e($row['url']); ?></a></td>
                            <td><?php echo e($row['group_name'] ?? '未分组'); ?></td>
                            <td><?php echo link_type_text((int)$row['type']); ?></td>
                            <td><?php echo link_status_text((int)$row['status']); ?></td>
                            <td><?php echo format_time($row['create_time'], 'Y-m-d H:i'); ?></td>
                            <td style="white-space: nowrap;">
                                <a href="<?php echo admin_url('Link', 'edit', ['id' => $row['id']]); ?>" class="btn btn-sm">编辑</a>
                                <a href="<?php echo admin_url('Link', 'delete', ['id' => $row['id']]); ?>" class="btn btn-sm btn-danger" onclick="return confirm('确定删除？')">删除</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    </form>

<!-- 分页 -->
<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php if ($page > 1): ?>
    <a href="<?php echo link_page_url(1, $pageSize); ?>" class="page-link">首页</a>
    <a href="<?php echo link_page_url($page - 1, $pageSize); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo link_page_url($i, $pageSize); ?>"
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo link_page_url($page + 1, $pageSize); ?>" class="page-link">下一页</a>
    <a href="<?php echo link_page_url($totalPages, $pageSize); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<script>
(function() {
    var checkAll = document.getElementById('checkAll');
    var rowChecks = document.querySelectorAll('.row-check');
    var batchBar = document.getElementById('batchBar');
    var batchCount = document.getElementById('batchCount');

    // 全选
    if (checkAll) {
        checkAll.addEventListener('change', function() {
            rowChecks.forEach(function(cb) { cb.checked = checkAll.checked; });
            updateBatch();
        });
    }

    function updateBatch() {
        var checked = [];
        rowChecks.forEach(function(cb) {
            if (cb.checked) checked.push(cb.value);
        });
        if (batchCount) batchCount.textContent = checked.length;
        if (batchBar) batchBar.style.display = checked.length > 0 ? 'flex' : 'none';
    }

    rowChecks.forEach(function(cb) {
        cb.addEventListener('change', updateBatch);
    });

    window.confirmBatch = function(actionText) {
        var checked = document.querySelectorAll('.row-check:checked');
        if (checked.length === 0) {
            alert('请先选择要操作的条目');
            return false;
        }
        return confirm('确定要' + actionText + '选中的 ' + checked.length + ' 项吗？');
    };
})();

// 拖拽排序（简单实现：通过 AJAX 提交新顺序）
let isDragging = false;
document.querySelectorAll('#linkTable tbody tr').forEach(row => {
    const handle = row.querySelector('.sort-handle');
    if (!handle) return;
    handle.style.cursor = 'move';
    handle.title = '拖拽可排序';
});
</script>

<style>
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
</style>
