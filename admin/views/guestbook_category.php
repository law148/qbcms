<?php
/**
 * 留言类别视图（独立页面）
 * 含类别添加/编辑表单 + 类别列表
 *
 * 接收变量：
 * @var array  $list       类别列表
 * @var array|null $editItem 当前编辑项
 * @var string $error     错误信息
 * @var int    $success   成功标记 (1=类别保存, 2=删除)
 * @var array  $admin     管理员信息
 */

$isEdit = !empty($editItem);
$formAction = $isEdit ? admin_url('GuestbookCategory', 'edit', ['id' => (int)$editItem['id']]) : admin_url('GuestbookCategory', 'add');
$submitLabel = $isEdit ? '保存修改' : '添加类别';
$formTitle = $isEdit ? '编辑类别 #' . (int)$editItem['id'] : '添加新类别';
$formColor = $isEdit ? '#faad14' : '#1a73e8';

$nameVal   = $isEdit ? e($editItem['name']) : '';
$sortVal    = $isEdit ? (int)$editItem['sort_order'] : '0';
$statusVal  = $isEdit ? (int)$editItem['status'] : 1;
$memberOnlyVal = $isEdit ? (int)($editItem['member_only'] ?? 0) : 0;
?>

<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>
<?php if ($success === 1): ?>
<div class="alert alert-success"><strong>&#10003; 操作成功！</strong> 类别已保存。</div>
<?php elseif ($success === 2): ?>
<div class="alert alert-success"><strong>&#10003; 删除成功！</strong> 类别已删除，关联留言已归到未分类。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>留言类别</h2>
        <p class="page-desc">管理留言板的类别分类</p>
    </div>
</div>

<!-- ===== 类别添加/编辑表单 ===== -->
<div class="panel">
    <div class="panel-header" style="border-left: 4px solid <?php echo $formColor; ?>;">
        <h3><?php echo $formTitle; ?></h3>
    </div>
    <div class="panel-body">
        <form method="post" action="<?php echo $formAction; ?>" class="settings-form">
            <div class="form-row-inline" style="align-items:flex-end;">
                <div class="form-group-inline" style="flex:2; min-width:200px;">
                    <label>类别名称 <span class="required">*</span></label>
                    <input type="text" name="name" value="<?php echo $nameVal; ?>" placeholder="如：建议反馈" required maxlength="50">
                </div>
                <div class="form-group-inline">
                    <label>排序</label>
                    <input type="number" name="sort_order" value="<?php echo $sortVal; ?>" placeholder="数字越小越靠前" style="width:80px;">
                </div>
                <div class="form-group-inline">
                    <label>状态</label>
                    <select name="status" style="width:80px;">
                        <option value="1" <?php echo $statusVal === 1 ? 'selected' : ''; ?>>启用</option>
                        <option value="0" <?php echo $statusVal === 0 ? 'selected' : ''; ?>>禁用</option>
                    </select>
                </div>
                <div class="form-group-inline">
                    <label>会员限制</label>
                    <label style="font-size:13px;color:#666;display:flex;align-items:center;gap:6px;">
                        <input type="hidden" name="member_only" value="0">
                        <input type="checkbox" name="member_only" value="1" <?php echo $memberOnlyVal === 1 ? 'checked' : ''; ?>>
                        仅登录会员可留言
                    </label>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn" style="background:<?php echo $formColor; ?>;"><?php echo $submitLabel; ?></button>
                    <?php if ($isEdit): ?>
                    <button type="button" class="btn" style="background:#999;" onclick="window.location.href='<?php echo admin_url('GuestbookCategory', 'categoryList'); ?>'">取消</button>
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- ===== 类别列表 ===== -->
<div class="panel">
    <div class="panel-header">
        <h3>类别列表</h3>
    </div>
    <div class="panel-body" style="padding:0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:60px;">ID</th>
                    <th>类别名称</th>
                    <th style="width:100px;">排序</th>
                    <th style="width:100px;">状态</th>
                    <th style="width:140px;">会员限制</th>
                    <th style="width:160px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="6" style="text-align:center;padding:40px;color:#999;">暂无类别</td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <tr>
                        <td style="text-align:center;"><?php echo (int)$row['id']; ?></td>
                        <td><?php echo e($row['name']); ?></td>
                        <td><?php echo (int)$row['sort_order']; ?></td>
                        <td>
                            <?php if ($row['status'] == 1): ?>
                            <span class="badge badge-success">启用</span>
                            <?php else: ?>
                            <span class="badge badge-muted">禁用</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($row['member_only'])): ?>
                            <span class="badge badge-warning">仅会员可留言</span>
                            <?php else: ?>
                            <span class="badge badge-muted">不限</span>
                            <?php endif; ?>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('GuestbookCategory', 'categoryList', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('GuestbookCategory', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除这个类别吗？关联的留言将变为未分类。');">删除</a>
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

.settings-form .form-group { margin-bottom: 16px; }
.settings-form .form-group label { display: block; margin-bottom: 6px; font-size: 14px; color: #555; font-weight: 500; }
.settings-form .form-group .required { color: #ff4d4f; }
.settings-form .form-group input[type="text"],
.settings-form .form-group input[type="number"],
.settings-form .form-group textarea,
.settings-form .form-group select {
    width: 100%; padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px;
    font-size: 14px; color: #333; font-family: inherit; box-sizing: border-box;
}
.settings-form .form-group input:focus,
.settings-form .form-group textarea:focus,
.settings-form .form-group select:focus {
    border-color: #4A6CF7; outline: none; box-shadow: 0 0 0 2px rgba(74,108,247,0.1);
}
.settings-form .form-group textarea { resize: vertical; }
.settings-form .form-group .hint { font-size: 12px; color: #999; margin-top: 4px; }

.form-row-inline { display: flex; gap: 16px; align-items: flex-start; flex-wrap: wrap; }
.form-group-inline { display: flex; flex-direction: column; gap: 4px; }
.form-group-inline label { font-size: 13px; color: #666; font-weight: 500; }
.form-group-inline input,
.form-group-inline select { padding: 8px 10px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; }
.form-group-inline input:focus,
.form-group-inline select:focus { border-color: #1a73e8; outline: none; }
.form-group-inline-actions { align-items: flex-end !important; }
.form-actions { display: flex; flex-direction: row; gap: 8px; align-items: flex-end; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: #f0fff0; color: #52c41a; }
.badge-muted { background: #f5f5f5; color: #999; }
.badge-warning { background: #fffbe6; color: #ad6800; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid #ddd; color: #555; background: #fff; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.td-actions { white-space: nowrap; }
</style>
