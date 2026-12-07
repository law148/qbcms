<?php
/**
 * 投稿审核列表视图
 *
 * 接收变量：
 * @var array $list       投稿列表
 * @var int   $total      总数
 * @var int   $totalPages 总页数
 * @var int   $page       当前页
 * @var int   $pageSize   每页条数
 * @var int   $status     状态筛选：-1全部 0待审核 1已发布
 * @var array $admin      管理员信息
 */

$approved   = (int)input('approved', 0, 'get');
$unapproved = (int)input('unapproved', 0, 'get');
$deleted    = (int)input('deleted', 0, 'get');
$errorMsg   = input('error', '', 'get');

if (!function_exists('contrib_page_url')) {
    function contrib_page_url($page, $status = -1, $pageSize = 0) {
        $params = ['page' => $page];
        if ($status >= 0) $params['status'] = $status;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Contribution', 'index', $params);
    }
}
?>

<?php if (!empty($approved)): ?>
<div class="alert alert-success"><strong>✓ 审核通过！</strong> 投稿已发布。</div>
<?php endif; ?>
<?php if (!empty($unapproved)): ?>
<div class="alert alert-success"><strong>✓ 操作成功！</strong> 投稿已隐藏。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 投稿已删除。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div style="margin-bottom:14px;padding:10px 14px;border-radius:8px;background:#f2f5ff;color:#1a5fd0;font-size:13px;">
    本页只列文章投稿。非文章模型（自定义模型）投稿在「业务工作台」办理：
    <a href="<?php echo admin_url('Business', 'index', ['post' => 1]); ?>" style="color:#1a5fd0;text-decoration:underline;">前往仅看投稿</a>
    。两处办理互不改写状态，文章投稿仍在本页审核与发布。
</div>

<div class="page-header">
    <div class="page-header-left">
        <h2>投稿审核</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 篇投稿</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Contribution', 'index'); ?>" class="filter-btn <?php echo $status === -1 ? 'active' : ''; ?>">全部</a>
        <a href="<?php echo admin_url('Contribution', 'index', ['status' => 0]); ?>" class="filter-btn <?php echo $status === 0 ? 'active' : ''; ?>">待审核</a>
        <a href="<?php echo admin_url('Contribution', 'index', ['status' => 1]); ?>" class="filter-btn <?php echo $status === 1 ? 'active' : ''; ?>">已发布</a>
        <label style="font-size:13px;color:#666;margin-left:14px;">每页</label>
        <select class="form-select-inline" onchange="location.href='<?php echo admin_url('Contribution', 'index', ['status' => $status]); ?>&pageSize='+this.value">
            <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
            <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
            <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
            <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
        </select>
    </div>
</div>

<div class="panel">
    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 50px;">ID</th>
                    <th>标题</th>
                    <th style="width: 100px;">栏目</th>
                    <th style="width: 120px;">投稿人</th>
                    <th style="width: 120px;">时间</th>
                    <th style="width: 80px;">状态</th>
                    <th style="width: 160px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="7" style="text-align: center; padding: 40px; color: #999;">
                        暂无投稿
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <tr>
                        <td style="text-align: center;"><?php echo (int)$row['id']; ?></td>
                        <td>
                            <a href="<?php echo article_url($row['id']); ?>" target="_blank" title="<?php echo e($row['title']); ?>">
                                <?php echo e(mb_substr($row['title'], 0, 35)); ?><?php echo mb_strlen($row['title']) > 35 ? '...' : ''; ?>
                            </a>
                        </td>
                        <td style="font-size: 12px;"><?php echo e($row['category_name'] ?: '-'); ?></td>
                        <td>
                            <?php if (!empty($row['member_username'])): ?>
                            <a href="<?php echo admin_url('Member', 'edit', ['id' => $row['member_id']]); ?>" title="编辑该会员">
                                <?php echo e($row['member_display_name'] ?: $row['member_username']); ?>
                            </a>
                            <?php else: ?>
                            <span style="color: #999;">会员已删除</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size: 12px; color: #999;">
                            <?php echo !empty($row['create_time']) ? date('Y-m-d H:i', $row['create_time']) : '-'; ?>
                        </td>
                        <td>
                            <?php if ($row['status'] == 1): ?>
                            <span class="badge badge-success">已发布</span>
                            <?php else: ?>
                            <span class="badge badge-warning">待审核</span>
                            <?php endif; ?>
                        </td>
                        <td class="td-actions">
                            <?php if ($row['status'] == 1): ?>
                            <form method="post" action="<?php echo admin_url('Contribution', 'unapprove', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">隐藏</button>
                            </form>
                            <?php else: ?>
                            <form method="post" action="<?php echo admin_url('Contribution', 'approve', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini btn-success-mini">通过</button>
                            </form>
                            <?php endif; ?>
                            <a href="<?php echo admin_url('Contribution', 'edit', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Contribution', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除这篇投稿吗？');">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php if ($page > 1): ?>
    <a href="<?php echo contrib_page_url(1, $status, $pageSize); ?>" class="page-link">首页</a>
    <a href="<?php echo contrib_page_url($page - 1, $status, $pageSize); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo contrib_page_url($i, $status, $pageSize); ?>"
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo contrib_page_url($page + 1, $status, $pageSize); ?>" class="page-link">下一页</a>
    <a href="<?php echo contrib_page_url($totalPages, $status, $pageSize); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.filter-btn { display: inline-block; padding: 5px 14px; font-size: 13px; border-radius: 4px; text-decoration: none; margin-left: 6px; border: 1px solid #ddd; color: #555; background: #fff; }
.filter-btn:hover { border-color: #4A6CF7; color: #4A6CF7; }
.filter-btn.active { background: #4A6CF7; color: #fff; border-color: #4A6CF7; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-body { padding: 0; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: #f0fff0; color: #52c41a; }
.badge-warning { background: #fffbe6; color: #fa8c16; }

.btn-mini, .btn-danger-mini, .btn-success-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid #ddd; color: #555; background: #fff; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-success-mini { color: #52c41a; border-color: #b7eb8f; }
.btn-success-mini:hover { background: #f0fff0; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.td-actions { white-space: nowrap; }

.pagination { display: flex; gap: 4px; justify-content: center; align-items: center; margin-top: 20px; }
.page-link { padding: 6px 12px; border: 1px solid #ddd; border-radius: 4px; text-decoration: none; color: #555; font-size: 13px; }
.page-link:hover { border-color: #4A6CF7; color: #4A6CF7; }
.page-link.active { background: #4A6CF7; color: #fff; border-color: #4A6CF7; }
.page-info { margin-left: 12px; font-size: 13px; color: #999; }
</style>
