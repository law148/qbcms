<?php
/**
 * 友情链接表单视图
 *
 * @var array  $link
 * @var array  $groups
 * @var bool   $isEdit
 * @var array  $admin
 */
$title = $isEdit ? '编辑链接' : '添加链接';
?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $title; ?></h2>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Link'); ?>" class="btn btn-secondary">&larr; 返回列表</a>
    </div>
</div>

<div class="panel">
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('Link', 'save'); ?>" class="admin-form">
            <input type="hidden" name="id" value="<?php echo (int)($link['id'] ?? 0); ?>">

            <div class="form-row">
                <div class="form-group" style="flex: 1;">
                    <label>网站名称 <span class="required">*</span></label>
                    <input type="text" name="name" value="<?php echo e($link['name'] ?? ''); ?>" required maxlength="100">
                </div>
                <div class="form-group" style="flex: 1;">
                    <label>网站URL <span class="required">*</span></label>
                    <input type="url" name="url" value="<?php echo e($link['url'] ?? ''); ?>" required maxlength="500" placeholder="https://">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group" style="flex: 1;">
                    <label>所属分组</label>
                    <select name="group_id">
                        <option value="0">-- 未分组 --</option>
                        <?php foreach ($groups as $g): ?>
                        <option value="<?php echo (int)$g['id']; ?>" <?php echo (($link['group_id'] ?? 0) == $g['id']) ? 'selected' : ''; ?>>
                            <?php echo e($g['name']); ?>（ID:<?php echo (int)$g['id']; ?>）
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="flex: 1;">
                    <label>链接类型</label>
                    <select name="type">
                        <option value="0" <?php echo (($link['type'] ?? 0) == 0) ? 'selected' : ''; ?>>文字链接</option>
                        <option value="1" <?php echo (($link['type'] ?? 0) == 1) ? 'selected' : ''; ?>>图片链接</option>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group" style="flex: 1;">
                    <label>Logo/图片地址</label>
                    <input type="text" name="logo" value="<?php echo e($link['logo'] ?? ''); ?>" maxlength="255" placeholder="图片链接时填写">
                </div>
                <div class="form-group" style="flex: 1;">
                    <label>联系邮箱</label>
                    <input type="email" name="email" value="<?php echo e($link['email'] ?? ''); ?>" maxlength="100">
                </div>
            </div>

            <div class="form-group">
                <label>网站描述</label>
                <textarea name="description" rows="3" maxlength="255"><?php echo e($link['description'] ?? ''); ?></textarea>
            </div>

            <div class="form-row">
                <div class="form-group" style="flex: 1;">
                    <label>排序权重</label>
                    <input type="number" name="sort_order" value="<?php echo (int)($link['sort_order'] ?? 0); ?>" min="0">
                    <p class="field-hint">数字越小越靠前</p>
                </div>
                <div class="form-group" style="flex: 1;">
                    <label>审核状态</label>
                    <select name="status">
                        <option value="0" <?php echo (($link['status'] ?? 0) == 0) ? 'selected' : ''; ?>>待审核</option>
                        <option value="1" <?php echo (($link['status'] ?? 0) == 1) ? 'selected' : ''; ?>>已通过</option>
                    </select>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary">保存</button>
                <a href="<?php echo admin_url('Link'); ?>" class="btn btn-secondary">取消</a>
            </div>
        </form>
    </div>
</div>
