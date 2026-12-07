<?php
/**
 * 权限点管理视图
 *
 * @var array  $rows  权限点
 * @var string $scope admin / member
 * @var int    $saved
 * @var string $error
 */
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>保存成功！</strong> 权限点名称已更新，授权页立即生效。</div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($error); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>权限点管理</h2>
        <p class="page-desc">维护权限键的显示名称、分组与启停。权限判定仍按键名执行，这里只改「授权页看到什么」。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Permission', 'index', ['scope' => 'admin']); ?>"
           class="btn-plain" style="<?php echo $scope === 'admin' ? 'border-color:#4A6CF7;color:#4A6CF7;' : ''; ?>">后台权限</a>
        <a href="<?php echo admin_url('Permission', 'index', ['scope' => 'member']); ?>"
           class="btn-plain" style="<?php echo $scope === 'member' ? 'border-color:#4A6CF7;color:#4A6CF7;' : ''; ?>">会员权限</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>新增权限点</h3></div>
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('Permission', 'save'); ?>" class="settings-form">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="scope" value="<?php echo e($scope); ?>">
            <div class="form-row">
                <div class="form-group">
                    <label>权限键</label>
                    <input type="text" name="name" required pattern="[a-z][a-z0-9_.]{0,63}"
                           placeholder="如 report_view">
                    <div class="hint">小写字母开头，可含数字、下划线与点；与控制器/插件声明的键一致</div>
                </div>
                <div class="form-group">
                    <label>显示名称</label>
                    <input type="text" name="label" placeholder="如 报表查看">
                </div>
                <div class="form-group">
                    <label>分组</label>
                    <input type="text" name="group_key" placeholder="如 content / system">
                </div>
                <div class="form-group">
                    <label>排序</label>
                    <input type="number" name="sort_order" value="0">
                </div>
            </div>
            <div class="form-actions" style="text-align:left;">
                <button type="submit" class="btn-primary">新增权限点</button>
            </div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>权限点列表（<?php echo count($rows); ?>）</h3></div>
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('Permission', 'saveAll'); ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="scope" value="<?php echo e($scope); ?>">
            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width:220px;">权限键</th>
                        <th style="width:220px;">显示名称</th>
                        <th style="width:140px;">分组</th>
                        <th style="width:90px;">排序</th>
                        <th style="width:90px;">状态</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><code><?php echo e($row['name']); ?></code></td>
                        <td><input type="text" name="label[<?php echo e($row['name']); ?>]"
                                   value="<?php echo e($row['label']); ?>" style="width:100%;"></td>
                        <td><input type="text" name="group_key[<?php echo e($row['name']); ?>]"
                                   value="<?php echo e($row['group_key']); ?>" style="width:100%;"></td>
                        <td><input type="number" name="sort_order[<?php echo e($row['name']); ?>]"
                                   value="<?php echo (int)$row['sort_order']; ?>" style="width:80px;"></td>
                        <td>
                            <select name="status[<?php echo e($row['name']); ?>]" style="width:80px;">
                                <option value="1" <?php echo (int)$row['status'] === 1 ? 'selected' : ''; ?>>启用</option>
                                <option value="0" <?php echo (int)$row['status'] === 0 ? 'selected' : ''; ?>>停用</option>
                            </select>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div class="form-actions" style="text-align:left;padding-top:12px;">
                <button type="submit" class="btn-primary">保存全部</button>
            </div>
        </form>
    </div>
</div>