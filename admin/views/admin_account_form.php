<?php
/**
 * 管理员创建/编辑表单视图
 *
 * 接收变量：
 * @var array|null  $editAdmin  管理员数据（编辑时有值）
 * @var array       $roles      角色列表
 * @var string      $error      错误信息
 * @var array       $admin      当前管理员
 */

$isEdit = !empty($editAdmin);
$adminId = $isEdit ? (int)$editAdmin['id'] : 0;
$isSuperAdmin = $isEdit && $adminId === 1;

$usernameVal = $isEdit ? e($editAdmin['username']) : '';
$roleIdVal = $isEdit ? (int)$editAdmin['role_id'] : 0;
$nicknameVal = $isEdit ? e($editAdmin['nickname'] ?? '') : '';

// 读取 role_name 时处理编码
$roleNameVal = '';
if ($isEdit && !empty($editAdmin['role_name'])) {
    $roleNameVal = e($editAdmin['role_name']);
}
?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $isEdit ? '编辑管理员' : '添加管理员'; ?></h2>
        <p class="page-desc"><?php echo $isEdit ? '修改管理员信息和角色分配' : '创建新的后台管理员账号'; ?></p>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3><?php echo $isEdit ? '编辑管理员 #' . $adminId : '创建新管理员'; ?></h3>
    </div>
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('AdminAccount', 'save'); ?>" class="admin-form">
            <input type="hidden" name="id" value="<?php echo $adminId; ?>">

            <div class="form-group">
                <label>用户名 <span class="required">*</span></label>
                <input type="text" name="username" value="<?php echo $usernameVal; ?>"
                       placeholder="登录用户名" required maxlength="30" style="width:300px;"
                       <?php echo $isSuperAdmin ? 'readonly' : ''; ?>>
                <?php if ($isSuperAdmin): ?>
                <span style="font-size:12px;color:#999;margin-left:8px;">超级管理员用户名不可修改</span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label>中文昵称</label>
                <input type="text" name="nickname" value="<?php echo $nicknameVal; ?>"
                       placeholder="后台显示的姓名，留空则显示用户名" maxlength="60" style="width:300px;">
                <span style="display:block;font-size:12px;color:#999;margin-top:6px;">仅影响后台显示（顶栏、列表、指派、日志），登录仍使用用户名</span>
            </div>

            <div class="form-group">
                <label>
                    密码
                    <?php if ($isEdit): ?>
                    <span style="font-weight:normal;font-size:12px;color:#999;margin-left:6px;">留空不修改</span>
                    <?php else: ?>
                    <span class="required">*</span>
                    <?php endif; ?>
                </label>
                <input type="password" name="password" value=""
                       placeholder="<?php echo $isEdit ? '输入新密码可修改密码' : '设置登录密码'; ?>"
                       <?php echo $isEdit ? '' : 'required'; ?>
                       maxlength="60" style="width:300px;">
            </div>

            <div class="form-group">
                <label>角色 <span class="required">*</span></label>
                <select name="role_id" style="width:300px;padding:8px 10px;border:1px solid #ddd;border-radius:4px;font-size:14px;"
                        <?php echo $isSuperAdmin ? 'disabled' : ''; ?>>
                    <option value="0">-- 请选择角色 --</option>
                    <?php foreach ($roles as $role): ?>
                    <?php
                    // 处理编码
                    $rName = $role['name'];
                    if (is_string($rName)) {
                        $rName = $rName;
                    }
                    $selected = ($roleIdVal === (int)$role['id']) ? 'selected' : '';
                    ?>
                    <option value="<?php echo (int)$role['id']; ?>" <?php echo $selected; ?>>
                        <?php echo e($rName); ?>
                        <?php if ((int)$role['id'] === 1): ?>（全部权限）<?php endif; ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($isSuperAdmin): ?>
                <input type="hidden" name="role_id" value="1">
                <span style="font-size:12px;color:#999;margin-left:8px;">超级管理员角色不可更改</span>
                <?php endif; ?>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn" style="background:#1a73e8;"><?php echo $isEdit ? '保存修改' : '创建管理员'; ?></button>
                <a href="<?php echo admin_url('AdminAccount'); ?>" class="btn" style="background:#999;text-decoration:none;">取消</a>
            </div>
        </form>
    </div>
</div>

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

.admin-form .form-group { margin-bottom: 20px; }
.admin-form .form-group > label { display: block; font-size: 13px; color: #666; font-weight: 500; margin-bottom: 8px; }
.admin-form .form-group input[type=text],
.admin-form .form-group input[type=password] { padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; }
.admin-form .form-group input:focus,
.admin-form .form-group select:focus { border-color: #1a73e8; outline: none; }
.admin-form .required { color: #ff4d4f; }

.form-actions { margin-top: 24px; display: flex; gap: 10px; align-items: center; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }
</style>
