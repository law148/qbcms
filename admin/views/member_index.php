<?php
/**
 * 会员列表视图
 *
 * 接收变量：
 * @var array $list       会员列表
 * @var int   $total      总数
 * @var int   $totalPages 总页数
 * @var int   $page       当前页
 * @var int   $pageSize   每页条数
 * @var array $admin      管理员信息
 */

$created  = (int)input('created', 0, 'get');
$updated  = (int)input('updated', 0, 'get');
$deleted  = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');

if (!function_exists('member_page_url')) {
    function member_page_url($page, $pageSize = 0) {
        $params = ['page' => $page];
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Member', 'index', $params);
    }
}
?>

<?php if (!empty($created)): ?>
<div class="alert alert-success"><strong>✓ 创建成功！</strong> 会员已添加。</div>
<?php endif; ?>
<?php if (!empty($updated)): ?>
<div class="alert alert-success"><strong>✓ 更新成功！</strong> 会员资料已更新。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 会员已删除。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>会员管理</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 名会员</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Member', 'create'); ?>" class="btn-primary">+ 添加会员</a>
    </div>
</div>

<div style="display:flex;justify-content:flex-end;align-items:center;gap:4px;font-size:13px;color:#666;margin-bottom:12px;">
    <label style="font-size:13px;color:#666;">每页</label>
    <select class="form-select-inline" onchange="location.href='<?php echo admin_url("Member","index"); ?>&pageSize='+this.value">
        <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
        <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
        <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
        <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
    </select>
    <label style="font-size:13px;color:#666;">条</label>
</div>

<div class="panel">
    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 50px;">ID</th>
                    <th style="width: 50px;">头像</th>
                    <th style="width: 120px;">用户名</th>
                    <th style="width: 120px;">显示名</th>
                    <th style="width: 100px;">角色</th>
                    <th style="width: 100px;">邮箱</th>
                    <th style="width: 100px;">电话</th>
                    <th style="width: 100px;">QQ</th>
                    <th style="width: 100px;">微信</th>
                    <th style="width: 60px;">性别</th>
                    <th style="width: 80px;">投稿权限</th>
                    <th style="width: 100px;">状态</th>
                    <th style="width: 150px;">注册时间</th>
                    <th style="width: 150px;">最后登录</th>
                    <th style="width: 140px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="15" style="text-align: center; padding: 40px; color: #999;">
                        暂无会员，点击「添加会员」创建
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <tr>
                        <td style="text-align: center;"><?php echo (int)$row['id']; ?></td>
                        <td style="text-align: center;">
                            <?php if (!empty($row['avatar'])): ?>
                            <img src="<?php echo e($row['avatar']); ?>" alt="头像" style="width:32px; height:32px; border-radius:50%; object-fit:cover;">
                            <?php else: ?>
                            <div style="width:32px; height:32px; border-radius:50%; background:#e8e8e8; display:inline-flex; align-items:center; justify-content:center; color:#999; font-size:14px;">
                                <?php echo e(mb_substr($row['display_name'] ?: $row['username'], 0, 1)); ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td><strong><?php echo e($row['username']); ?></strong></td>
                        <td><?php echo e($row['display_name']); ?></td>
                        <td>
                            <?php if (!empty($row['role_name'])): ?>
                            <span class="badge badge-info"><?php echo e($row['role_name']); ?></span>
                            <?php else: ?>
                            <span class="badge badge-muted">未分配</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size: 12px; color: #999;"><?php echo e($row['email'] ?: '-'); ?></td>
                        <td style="font-size: 12px; color: #999;"><?php echo e($row['phone'] ?: '-'); ?></td>
                        <td style="font-size: 12px; color: #999;"><?php echo e($row['qq'] ?: '-'); ?></td>
                        <td style="font-size: 12px; color: #999;"><?php echo e($row['wechat'] ?: '-'); ?></td>
                        <td style="text-align: center; font-size: 12px;">
                            <?php
                            $genderLabels = [0 => '保密', 1 => '男', 2 => '女'];
                            echo e($genderLabels[(int)$row['gender']] ?? '保密');
                            ?>
                        </td>
                        <td style="text-align: center;">
                            <?php if ((int)$row['category_count'] > 0): ?>
                            <span class="badge badge-success"><?php echo (int)$row['category_count']; ?> 个栏目</span>
                            <?php else: ?>
                            <span class="badge badge-muted">无</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['status'] == 1): ?>
                            <span class="badge badge-success">正常</span>
                            <?php else: ?>
                            <span class="badge badge-danger">禁用</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size: 12px; color: #999;">
                            <?php echo !empty($row['reg_time']) ? date('Y-m-d H:i', $row['reg_time']) : '-'; ?>
                        </td>
                        <td style="font-size: 12px; color: #999;">
                            <?php echo !empty($row['login_time']) ? date('Y-m-d H:i', $row['login_time']) : '从未登录'; ?>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Member', 'edit', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Member', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除会员「<?php echo e($row['username']); ?>」吗？\n该会员的投稿、评论、留言记录会保留但不再关联会员。');">删除</a>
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
    <a href="<?php echo member_page_url(1, $pageSize); ?>" class="page-link">首页</a>
    <a href="<?php echo member_page_url($page - 1, $pageSize); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo member_page_url($i, $pageSize); ?>"
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo member_page_url($page + 1, $pageSize); ?>" class="page-link">下一页</a>
    <a href="<?php echo member_page_url($totalPages, $pageSize); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.btn-primary { display: inline-block; padding: 8px 16px; font-size: 14px; border-radius: 4px; text-decoration: none; background: #4A6CF7; color: #fff; }
.btn-primary:hover { background: #3b5de7; }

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
.badge-muted { background: #f5f5f5; color: #999; }
.badge-danger { background: #fff2f0; color: #ff4d4f; }
.badge-info { background: #e6f7ff; color: #1890ff; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid #ddd; color: #555; background: #fff; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.td-actions { white-space: nowrap; }

.pagination { display: flex; gap: 4px; justify-content: center; align-items: center; margin-top: 20px; }
.page-link { padding: 6px 12px; border: 1px solid #ddd; border-radius: 4px; text-decoration: none; color: #555; font-size: 13px; }
.page-link:hover { border-color: #4A6CF7; color: #4A6CF7; }
.page-link.active { background: #4A6CF7; color: #fff; border-color: #4A6CF7; }
.page-info { margin-left: 12px; font-size: 13px; color: #999; }
</style>
