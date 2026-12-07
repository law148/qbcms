<?php
/**
 * 会员角色创建/编辑表单视图
 *
 * 接收变量：
 * @var array|null     $role           角色数据（编辑时有值）
 * @var array          $permMap        权限点映射 [key => name]
 * @var array          $selectedPerms  已选权限
 * @var bool           $isSuper        是否为全部权限
 * @var int            $defaultRoleId  系统设置里的注册默认角色 ID
 * @var array          $admin          管理员信息
 */

$isEdit = !empty($role);
$roleId = $isEdit ? (int)$role['id'] : 0;
// 内置角色（id=1）受保护：不可改名、不可禁用；注册默认角色由系统设置决定，此处仅作标记
$isBuiltinRole = $isEdit && $roleId == 1;
$isRegisterDefault = $isEdit && $roleId > 0 && $roleId === (int)($defaultRoleId ?? 1);
?>
<?php $error = input('error', '', 'get'); ?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $isEdit ? '编辑会员角色' : '新建会员角色'; ?></h2>
        <p class="page-desc">勾选该角色可使用的前台功能模块</p>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3><?php echo $isEdit ? '编辑角色 #' . $roleId : '创建新角色'; ?></h3>
    </div>
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('MemberRole', 'save'); ?>" class="role-form">
            <input type="hidden" name="id" value="<?php echo $roleId; ?>">

            <div class="form-group">
                <label>角色名称 <span class="required">*</span></label>
                <input type="text" name="name" value="<?php echo $isEdit ? e($role['name']) : ''; ?>"
                       placeholder="如：高级会员" required maxlength="50" style="width:300px;"
                       <?php echo $isBuiltinRole ? 'readonly' : ''; ?>>
                <?php if ($isBuiltinRole): ?>
                <span style="font-size:12px;color:#999;margin-left:8px;">内置角色名称不可修改</span>
                <?php endif; ?>
                <?php if ($isRegisterDefault): ?>
                <span class="badge badge-super" style="margin-left:8px;" title="由系统设置指定">注册默认</span>
                <span style="font-size:12px;color:#999;">该角色为新会员注册时的默认角色，如需改选请在系统设置中调整</span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label>角色描述</label>
                <input type="text" name="description" value="<?php echo $isEdit ? e($role['description'] ?? '') : ''; ?>"
                       placeholder="简要描述该角色的职责" maxlength="200" style="width:400px;">
            </div>

            <?php if (!$isBuiltinRole): ?>
            <div class="form-group">
                <label>状态</label>
                <select name="status" style="padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;">
                    <option value="1" <?php echo ($isEdit && $role['status'] == 1) ? 'selected' : ''; ?>>启用</option>
                    <option value="0" <?php echo ($isEdit && $role['status'] == 0) ? 'selected' : ''; ?>>禁用</option>
                </select>
                <span style="font-size:12px;color:#999;margin-left:8px;">禁用后该角色会员将无法使用前台功能</span>
            </div>
            <?php else: ?>
            <input type="hidden" name="status" value="1">
            <?php endif; ?>

            <div class="form-group">
                <label>权限分配</label>
                <div class="perm-options">
                    <label class="perm-checkbox perm-all">
                        <input type="checkbox" name="is_super" value="1" id="permSuper"
                               <?php echo $isSuper ? 'checked' : ''; ?>
                               <?php echo $isBuiltinRole ? 'disabled' : ''; ?>
                               onchange="toggleAllPerms(this);">
                        <span><strong>全部权限</strong></span>
                        <span style="font-size:12px;color:#999;margin-left:6px;">勾选后拥有所有前台功能权限</span>
                    </label>

                    <div class="perm-grid" id="permGrid" style="<?php echo $isSuper ? 'opacity:0.5;pointer-events:none;' : ''; ?>">
                        <?php foreach ($permMap as $permKey => $permName): ?>
                        <label class="perm-checkbox">
                            <input type="checkbox" name="perms[]" value="<?php echo e($permKey); ?>"
                                   <?php echo in_array($permKey, $selectedPerms) ? 'checked' : ''; ?>>
                            <span><?php echo e($permName); ?></span>
                            <code style="font-size:11px;color:#aaa;margin-left:4px;"><?php echo e($permKey); ?></code>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn" style="background:#1a73e8;"><?php echo $isEdit ? '保存修改' : '创建角色'; ?></button>
                <a href="<?php echo admin_url('MemberRole'); ?>" class="btn" style="background:#999;text-decoration:none;">取消</a>
            </div>
        </form>
    </div>
</div>

<script>
function toggleAllPerms(checkbox) {
    var grid = document.getElementById('permGrid');
    if (checkbox.checked) {
        grid.style.opacity = '0.5';
        grid.style.pointerEvents = 'none';
        grid.querySelectorAll('input[type=checkbox]').forEach(function(cb) {
            cb.checked = false;
        });
    } else {
        grid.style.opacity = '1';
        grid.style.pointerEvents = 'auto';
    }
}
</script>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 14px 20px; border-bottom: 1px solid #f0f0f0; background: #fafafa; }
.panel-header h3 { font-size: 15px; color: #333; margin: 0; }
.panel-body { padding: 20px; }

.role-form .form-group { margin-bottom: 20px; }
.role-form .form-group > label { display: block; font-size: 13px; color: #666; font-weight: 500; margin-bottom: 8px; }
.role-form .form-group input[type=text] { padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; }
.role-form .form-group input[type=text]:focus { border-color: #1a73e8; outline: none; }
.role-form .required { color: #ff4d4f; }

.perm-options { border: 1px solid #e8e8e8; border-radius: 6px; padding: 16px; background: #fafafa; }
.perm-all { display: flex; align-items: center; padding: 10px 12px; margin-bottom: 12px; background: #fff; border: 1px solid #d9d9d9; border-radius: 4px; }
.perm-all input { margin-right: 8px; }

.perm-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 8px; }
.perm-checkbox { display: flex; align-items: center; padding: 8px 12px; background: #fff; border: 1px solid #e8e8e8; border-radius: 4px; cursor: pointer; font-size: 14px; }
.perm-checkbox:hover { border-color: #1a73e8; background: #f7f9fc; }
.perm-checkbox input { margin-right: 8px; }
.perm-checkbox code { background: #f5f5f5; padding: 0 4px; border-radius: 2px; }

.form-actions { margin-top: 24px; display: flex; gap: 10px; align-items: center; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }
</style>
