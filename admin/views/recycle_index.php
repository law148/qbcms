<?php
/**
 * 回收站列表视图
 *
 * 接收变量：
 * @var array  $list        回收站记录列表
 * @var int    $total       总数
 * @var int    $totalPages  总页数
 * @var int    $page        当前页
 * @var int    $pageSize    每页条数
 * @var string $typeFilter  当前筛选类型
 * @var array  $types       类型列表（key => label）
 * @var array  $admin       管理员信息
 */

$restored  = (int)input('restored', 0, 'get');
$destroyed = (int)input('destroyed', 0, 'get');
$cleared   = (int)input('cleared', 0, 'get');
$errorMsg  = input('error', '', 'get');

// 构建分页 URL（保留类型筛选）
if (!function_exists('recycle_page_url')) {
    function recycle_page_url($page, $typeFilter, $pageSize = 0) {
        $params = ['page' => $page];
        if (!empty($typeFilter)) $params['type'] = $typeFilter;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Recycle', 'index', $params);
    }
}
?>

<?php if (!empty($restored)): ?>
<div class="alert alert-success"><strong>✓ 恢复成功！</strong> 记录已还原到原表。</div>
<?php endif; ?>
<?php if (!empty($destroyed)): ?>
<div class="alert alert-success"><strong>✓ 彻底删除成功！</strong> 记录已永久删除。</div>
<?php endif; ?>
<?php if (!empty($cleared)): ?>
<div class="alert alert-success"><strong>✓ 清空成功！</strong> 回收站已全部清空。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>回收站</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 条记录</p>
    </div>
    <div class="page-header-right">
        <?php if (!empty($list)): ?>
        <a href="<?php echo admin_url('Recycle', 'clearAll'); ?>"
           class="btn btn-danger"
           onclick="return confirm('警告：确定清空回收站吗？所有记录将被永久删除，此操作不可恢复！');">清空回收站</a>
        <?php endif; ?>
    </div>
</div>

<!-- 筛选器 + 分页条数 -->
<div class="panel" style="margin-bottom: 12px;">
    <div class="panel-body" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <form method="get" action="" class="filter-bar">
            <input type="hidden" name="c" value="Recycle">
            <input type="hidden" name="a" value="index">
            <div class="filter-group">
                <label>内容类型</label>
                <select name="type" onchange="this.form.submit()">
                    <option value="" <?php echo $typeFilter === '' ? 'selected' : ''; ?>>全部类型</option>
                    <?php foreach ($types as $key => $label): ?>
                    <option value="<?php echo e($key); ?>" <?php echo $typeFilter === $key ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
        <div style="display:flex;align-items:center;gap:4px;font-size:13px;color:#666;">
            <label style="font-size:13px;color:#666;">每页</label>
            <select class="form-select-inline" onchange="location.href='<?php echo admin_url("Recycle","index",["type"=>urlencode($typeFilter)]); ?>&pageSize='+this.value">
                <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
                <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
                <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
                <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
            </select>
            <label style="font-size:13px;color:#666;">条</label>
        </div>
    </div>
</div>

<!-- 回收站表格 -->
<div class="panel">
    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 50px;">ID</th>
                    <th style="width: 80px;">类型</th>
                    <th>标题/摘要</th>
                    <th style="width: 100px;">删除人</th>
                    <th style="width: 150px;">删除时间</th>
                    <th style="width: 180px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="6" style="text-align: center; padding: 40px; color: #999;">
                        回收站为空
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <tr>
                        <td style="text-align: center;"><?php echo (int)$row['id']; ?></td>
                        <td>
                            <span class="badge badge-type-<?php echo e($row['type']); ?>"><?php echo e($row['type_label']); ?></span>
                        </td>
                        <td style="font-size: 13px; color: #555;">
                            <?php echo e(mb_substr($row['title'], 0, 80)); ?>
                            <?php if (mb_strlen($row['title']) > 80) echo '...'; ?>
                        </td>
                        <td style="font-size: 12px; color: #999;"><?php echo e($row['admin_name']); ?></td>
                        <td style="font-size: 12px; color: #999;"><?php echo e($row['delete_time_str']); ?></td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Recycle', 'restore', ['id' => $row['id']]); ?>"
                               class="btn-mini">恢复</a>
                            <a href="<?php echo admin_url('Recycle', 'destroy', ['id' => $row['id']]); ?>"
                               class="btn-danger-mini"
                               onclick="return confirm('警告：彻底删除后不可恢复，确定吗？');">彻底删除</a>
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
    <a href="<?php echo recycle_page_url(1, $typeFilter, $pageSize); ?>" class="page-link">首页</a>
    <a href="<?php echo recycle_page_url($page - 1, $typeFilter, $pageSize); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo recycle_page_url($i, $typeFilter, $pageSize); ?>"
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo recycle_page_url($page + 1, $typeFilter, $pageSize); ?>" class="page-link">下一页</a>
    <a href="<?php echo recycle_page_url($totalPages, $typeFilter, $pageSize); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-body { padding: 20px; }

.filter-bar { display: flex; gap: 16px; align-items: flex-end; flex-wrap: wrap; }
.filter-group { display: flex; flex-direction: column; gap: 4px; }
.filter-group label { font-size: 12px; color: #666; }
.filter-group select { padding: 6px 10px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; min-width: 120px; }
.filter-group select:focus { border-color: #1a73e8; outline: none; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-type-article { background: #e6f7ff; color: #1890ff; }
.badge-type-comment { background: #f6ffed; color: #52c41a; }
.badge-type-guestbook { background: #fff7e6; color: #fa8c16; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid #ddd; color: #555; background: #fff; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }
.btn-danger { background: #ff4d4f; }
.btn-danger:hover { background: #ff7875; }

.td-actions { white-space: nowrap; }

.pagination { display: flex; gap: 4px; justify-content: center; align-items: center; margin-top: 20px; }
.page-link { padding: 6px 12px; border: 1px solid #ddd; border-radius: 4px; text-decoration: none; color: #555; font-size: 13px; }
.page-link:hover { border-color: #4A6CF7; color: #4A6CF7; }
.page-link.active { background: #4A6CF7; color: #fff; border-color: #4A6CF7; }
.page-info { margin-left: 12px; font-size: 13px; color: #999; }
</style>
