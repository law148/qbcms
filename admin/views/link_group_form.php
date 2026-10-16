<?php
/**
 * 友情链接分组表单视图
 *
 * @var array $group
 * @var bool  $isEdit
 * @var array $admin
 */
$title = $isEdit ? '编辑分组' : '添加分组';
?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $title; ?></h2>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('LinkGroup'); ?>" class="btn btn-secondary">&larr; 返回列表</a>
    </div>
</div>

<div class="panel">
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('LinkGroup', 'save'); ?>" class="admin-form">
            <input type="hidden" name="id" value="<?php echo (int)($group['id'] ?? 0); ?>">

            <div class="form-group">
                <label>分组名称 <span class="required">*</span></label>
                <input type="text" name="name" value="<?php echo e($group['name'] ?? ''); ?>" required maxlength="100">
            </div>

            <div class="form-row">
                <div class="form-group" style="flex: 1;">
                    <label>排序权重</label>
                    <input type="number" name="sort_order" value="<?php echo (int)($group['sort_order'] ?? 0); ?>" min="0">
                    <p class="field-hint">数字越小越靠前</p>
                </div>
                <div class="form-group" style="flex: 1;">
                    <label>状态</label>
                    <select name="status">
                        <option value="1" <?php echo (($group['status'] ?? 1) == 1) ? 'selected' : ''; ?>>启用</option>
                        <option value="0" <?php echo (($group['status'] ?? 1) == 0) ? 'selected' : ''; ?>>禁用</option>
                    </select>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary">保存</button>
                <a href="<?php echo admin_url('LinkGroup'); ?>" class="btn btn-secondary">取消</a>
            </div>
        </form>
    </div>
</div>
