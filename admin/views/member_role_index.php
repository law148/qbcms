<?php
/**
 * 会员角色管理列表视图
 *
 * 接收变量：
 * @var array  $roles         角色列表
 * @var int    $defaultRoleId 系统设置里的注册默认角色 ID（member_register_default_role）
 * @var string $error         错误信息
 * @var int    $success       成功标记 (1=编辑成功, 2=创建成功, 3=删除成功)
 * @var array  $admin         管理员信息
 */
?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>
<?php if ($success === 1): ?>
<div class="alert alert-success"><strong>✓</strong> 会员角色已更新。</div>
<?php elseif ($success === 2): ?>
<div class="alert alert-success"><strong>✓</strong> 会员角色已创建。</div>
<?php elseif ($success === 3): ?>
<div class="alert alert-success"><strong>✓</strong> 会员角色已删除。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>会员角色管理</h2>
        <p class="page-desc">创建会员角色并分配前台权限，控制各会员可使用的功能（投稿、评论、留言等）；标有「注册默认」的角色即系统设置中指定的默认注册角色</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('MemberRole', 'form'); ?>" class="btn" style="background:#1a73e8;text-decoration:none;">+ 新建角色</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>角色列表</h3>
    </div>
    <div class="panel-body" style="padding:0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:60px;">ID</th>
                    <th>角色名称</th>
                    <th>描述</th>
                    <th style="width:100px;">会员数</th>
                    <th style="width:280px;">权限范围</th>
                    <th style="width:120px;">状态</th>
                    <th style="width:160px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($roles)): ?>
                <tr>
                    <td colspan="7" style="text-align:center;padding:40px;color:#999;">暂无角色</td>
                </tr>
                <?php else: ?>
                    <?php foreach ($roles as $row): ?>
                    <tr>
                        <td style="text-align:center;"><?php echo (int)$row['id']; ?></td>
                        <td>
                            <?php echo e($row['name']); ?>
                            <?php if ((int)$row['id'] === (int)($defaultRoleId ?? 1)): ?>
                            <span class="badge badge-super" title="系统设置中的默认注册角色">注册默认</span>
                            <?php endif; ?>
                            <?php if ((int)$row['id'] === 1): ?>
                            <span class="badge badge-muted" title="系统内置角色，不可删除、不可改名">内置</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo e($row['description'] ?: '-'); ?></td>
                        <td style="text-align:center;"><?php echo (int)$row['member_count']; ?></td>
                        <td>
                            <?php if (in_array('*', $row['perm_list'])): ?>
                            <span class="badge badge-success">全部权限</span>
                            <?php else: ?>
                            <span style="font-size:12px;color:#666;"><?php echo count($row['perm_list']); ?> 项权限</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['status'] == 1): ?>
                            <span class="badge badge-success">启用</span>
                            <?php else: ?>
                            <span class="badge badge-muted">禁用</span>
                            <?php endif; ?>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('MemberRole', 'form', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <?php if ($row['id'] != 1): ?>
                            <a href="<?php echo admin_url('MemberRole', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除角色「<?php echo e($row['name']); ?>」吗？该角色下不能有会员。');">删除</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error   { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 14px 20px; border-bottom: 1px solid #f0f0f0; background: #fafafa; }
.panel-header h3 { font-size: 15px; color: #333; margin: 0; }
.panel-body { padding: 20px; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: #f0fff0; color: #52c41a; }
.badge-muted { background: #f5f5f5; color: #999; }
.badge-super { background: #fff7e6; color: #fa8c16; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid #ddd; color: #555; background: #fff; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.td-actions { white-space: nowrap; }
</style>
