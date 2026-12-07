<?php
/**
 * 日志列表视图
 *
 * 接收变量：
 * @var array  $list          日志记录列表
 * @var int    $total         总数
 * @var int    $totalPages    总页数
 * @var int    $page          当前页
 * @var int    $pageSize      每页条数
 * @var array  $filters       筛选条件 [module, action, admin_id, keyword, start_time, end_time]
 * @var array  $moduleLabels  模块中文名映射
 * @var array  $actionLabels  操作类型中文名映射
 * @var string $startDate     开始日期（Y-m-d）
 * @var string $endDate       结束日期（Y-m-d）
 * @var array  $admin         管理员信息
 */

$deleted       = (int)input('deleted', 0, 'get');
$cleared       = (int)input('cleared', 0, 'get');
$batch_deleted = (int)input('batch_deleted', 0, 'get');

if (!function_exists('log_page_url')) {
    function log_page_url($page, $filters, $startDate, $endDate, $pageSize = 0) {
        $params = ['page' => $page];
        if (!empty($filters['module']))   $params['module']     = $filters['module'];
        if (!empty($filters['action']))   $params['action']     = $filters['action'];
        if (!empty($filters['admin_id'])) $params['admin_id']   = $filters['admin_id'];
        if (!empty($filters['keyword']))  $params['keyword']     = $filters['keyword'];
        if (!empty($startDate))           $params['start_date']  = $startDate;
        if (!empty($endDate))             $params['end_date']    = $endDate;
        if ($pageSize > 0)                $params['pageSize']    = $pageSize;
        return admin_url('Log', 'index', $params);
    }
}

// 当前管理员权限
$canDelete = in_array('*', $admin['permissions'] ?? []) || in_array('log_delete', $admin['permissions'] ?? []);
$canClear  = in_array('*', $admin['permissions'] ?? []) || in_array('log_clear', $admin['permissions'] ?? []);
$canConfig = in_array('*', $admin['permissions'] ?? []) || in_array('log_config', $admin['permissions'] ?? []);
?>

<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 日志已标记删除（等保合规：不物理删除），可在"日志审计"中查看或恢复。</div>
<?php endif; ?>
<?php if (!empty($cleared)): ?>
<div class="alert alert-success"><strong>✓ 清空成功！</strong> 全部日志已标记删除（等保合规：不物理删除），可在"日志审计"中查看或恢复。</div>
<?php endif; ?>
<?php if (!empty($batch_deleted)): ?>
<div class="alert alert-success"><strong>✓ 批量删除成功！</strong> 共标记删除 <?php echo $batch_deleted; ?> 条日志（可在"日志审计"中查看或恢复）。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>操作日志</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 条记录</p>
    </div>
    <div class="page-header-right">
        <?php if (in_array('*', $admin['permissions'] ?? [])): ?>
        <a href="<?php echo admin_url('Log', 'audit'); ?>" class="btn" style="background:#722ed1;">日志审计（含已删除）</a>
        <?php endif; ?>
        <?php if ($canConfig): ?>
        <a href="<?php echo admin_url('Log', 'config'); ?>" class="btn" style="background:#1a73e8;">日志配置</a>
        <?php endif; ?>
        <?php if ($canClear && !empty($list)): ?>
        <a href="<?php echo admin_url('Log', 'clear'); ?>"
           class="btn btn-danger"
           onclick="return confirm('警告：确定清空全部日志吗？记录将标记删除并从列表隐藏（等保合规不物理删除），可在日志审计中恢复。');">清空日志</a>
        <?php endif; ?>
    </div>
</div>

<!-- 筛选面板 -->
<div class="panel" style="margin-bottom: 16px;">
    <div class="panel-body">
        <form method="get" action="" class="filter-bar">
            <input type="hidden" name="c" value="Log">
            <input type="hidden" name="a" value="index">
            <div class="filter-group">
                <label>功能模块</label>
                <select name="module">
                    <option value="">全部模块</option>
                    <?php foreach ($moduleLabels as $key => $label): ?>
                    <option value="<?php echo e($key); ?>" <?php echo $filters['module'] === $key ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>操作类型</label>
                <select name="action">
                    <option value="">全部操作</option>
                    <?php foreach ($actionLabels as $key => $label): ?>
                    <option value="<?php echo e($key); ?>" <?php echo $filters['action'] === $key ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>开始日期</label>
                <input type="date" name="start_date" value="<?php echo e($startDate); ?>" style="padding:6px 10px;border:1px solid #ddd;border-radius:4px;font-size:14px;">
            </div>
            <div class="filter-group">
                <label>结束日期</label>
                <input type="date" name="end_date" value="<?php echo e($endDate); ?>" style="padding:6px 10px;border:1px solid #ddd;border-radius:4px;font-size:14px;">
            </div>
            <div class="filter-group" style="flex:1;min-width:200px;">
                <label>关键词（对象名称/管理员）</label>
                <input type="text" name="keyword" value="<?php echo e($filters['keyword']); ?>" placeholder="搜索..." style="padding:6px 10px;border:1px solid #ddd;border-radius:4px;font-size:14px;width:100%;">
            </div>
            <div class="filter-group" style="flex-direction:row; align-items:flex-end; gap:8px;">
                <button type="submit" class="btn" style="background:#1a73e8;">筛选</button>
                <a href="<?php echo admin_url('Log'); ?>" class="btn" style="background:#999;">重置</a>
            </div>
        </form>
    </div>
</div>

<!-- 分页条数 -->
<div style="display:flex;justify-content:flex-end;align-items:center;gap:4px;font-size:13px;color:#666;margin-bottom:12px;">
    <label style="font-size:13px;color:#666;">每页</label>
    <select class="form-select-inline" onchange="location.href='<?php echo log_page_url(1, $filters, $startDate, $endDate, $pageSize); ?>&pageSize='+this.value">
        <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
        <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
        <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
        <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
    </select>
    <label style="font-size:13px;color:#666;">条</label>
</div>

<!-- 日志表格 -->
<div class="panel">
    <div class="panel-body" style="padding: 0; overflow-x: auto;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 50px;">ID</th>
                    <th style="width: 90px;">管理员</th>
                    <th style="width: 80px;">模块</th>
                    <th style="width: 70px;">操作</th>
                    <th>对象</th>
                    <th style="width: 130px;">IP</th>
                    <th style="width: 150px;">时间</th>
                    <th style="width: 100px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="8" style="text-align: center; padding: 40px; color: #999;">
                        暂无日志记录
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <tr>
                        <td style="text-align: center;"><?php echo (int)$row['id']; ?></td>
                        <td style="font-size: 13px;"><?php echo e($row['admin_display'] ?? $row['admin_username']); ?></td>
                        <td>
                            <span class="badge badge-module-<?php echo e($row['module']); ?>"><?php echo e($row['module_label']); ?></span>
                        </td>
                        <td>
                            <span class="badge badge-action-<?php echo e($row['action']); ?>"><?php echo e($row['action_label']); ?></span>
                        </td>
                        <td style="font-size: 13px; color: #555;">
                            <?php if (!empty($row['object_name'])): ?>
                                <?php echo e(mb_substr($row['object_name'], 0, 60)); ?>
                                <?php if (mb_strlen($row['object_name']) > 60) echo '...'; ?>
                            <?php elseif (!empty($row['object_id'])): ?>
                                <span style="color:#aaa;">#<?php echo (int)$row['object_id']; ?></span>
                            <?php else: ?>
                                <span style="color:#ccc;">-</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size: 12px; color: #999;"><?php echo e($row['ip']); ?></td>
                        <td style="font-size: 12px; color: #999;"><?php echo e($row['time_str']); ?></td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Log', 'detail', ['id' => $row['id']]); ?>" class="btn-mini">详情</a>
                            <?php if ($canDelete): ?>
                            <a href="<?php echo admin_url('Log', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-danger-mini"
                               onclick="return confirm('确定删除这条日志吗？将标记删除并从列表隐藏，可在日志审计中恢复。');">删除</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 批量删除表单 -->
<?php if ($canDelete && !empty($list)): ?>
<div class="panel" style="margin-top: 16px;">
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('Log', 'batchDelete'); ?>" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;">
            <div class="filter-group">
                <label>批量删除 - 功能模块</label>
                <select name="module">
                    <option value="">全部模块</option>
                    <?php foreach ($moduleLabels as $key => $label): ?>
                    <option value="<?php echo e($key); ?>"><?php echo e($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>截止日期</label>
                <input type="date" name="end_date" style="padding:6px 10px;border:1px solid #ddd;border-radius:4px;font-size:14px;">
            </div>
            <div class="filter-group">
                <button type="submit" class="btn btn-danger" onclick="return confirm('警告：将删除符合以上条件的所有日志，确定吗？');">批量删除</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- 分页 -->
<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php if ($page > 1): ?>
    <a href="<?php echo log_page_url(1, $filters, $startDate, $endDate, $pageSize); ?>" class="page-link">首页</a>
    <a href="<?php echo log_page_url($page - 1, $filters, $startDate, $endDate, $pageSize); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo log_page_url($i, $filters, $startDate, $endDate, $pageSize); ?>"
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo log_page_url($page + 1, $filters, $startDate, $endDate, $pageSize); ?>" class="page-link">下一页</a>
    <a href="<?php echo log_page_url($totalPages, $filters, $startDate, $endDate, $pageSize); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }
.page-header-right { display: flex; gap: 8px; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-body { padding: 20px; }

.filter-bar { display: flex; gap: 16px; align-items: flex-end; flex-wrap: wrap; }
.filter-group { display: flex; flex-direction: column; gap: 4px; }
.filter-group label { font-size: 12px; color: #666; }
.filter-group select { padding: 6px 10px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; min-width: 120px; }
.filter-group select:focus { border-color: #1a73e8; outline: none; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; white-space: nowrap; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-module-category  { background: #e6f7ff; color: #1890ff; }
.badge-module-article   { background: #f6ffed; color: #52c41a; }
.badge-module-comment   { background: #fff7e6; color: #fa8c16; }
.badge-module-guestbook { background: #fff0f6; color: #eb2f96; }
.badge-module-topic     { background: #f9f0ff; color: #722ed1; }
.badge-module-member    { background: #e6fffb; color: #13c2c2; }
.badge-module-setting   { background: #f5f5f5; color: #595959; }
.badge-module-admin     { background: #fff1f0; color: #cf1322; }
.badge-module-role      { background: #fcffe6; color: #a0d911; }
.badge-module-recycle   { background: #fffbe6; color: #d4b106; }
.badge-module-login     { background: #e6f4ff; color: #0958d9; }
.badge-module-log       { background: #ebecff; color: #4a4ad6; }
.badge-module-page      { background: #f0f5ff; color: #2f54eb; }
.badge-module-tag       { background: #f9f0ff; color: #722ed1; }

.badge-action-add     { background: #f6ffed; color: #389e0d; }
.badge-action-edit    { background: #e6f7ff; color: #096dd9; }
.badge-action-delete  { background: #fff1f0; color: #cf1322; }
.badge-action-audit   { background: #fff7e6; color: #d46b08; }
.badge-action-login   { background: #e6fffb; color: #08979c; }
.badge-action-logout  { background: #f5f5f5; color: #595959; }
.badge-action-clear   { background: #fff1f0; color: #cf1322; }
.badge-action-restore { background: #f6ffed; color: #389e0d; }
.badge-action-config  { background: #fff7e6; color: #d46b08; }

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
