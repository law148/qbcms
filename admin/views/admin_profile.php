<?php
/**
 * 个人信息视图（管理员自助修改自己的用户名与密码）
 *
 * 接收变量：
 * @var array|null $me       当前登录管理员（含 role_name）
 * @var string     $error    错误信息
 * @var int        $success  成功标记（1=已保存）
 * @var array      $admin    当前管理员
 */

$adminId = (int)($me['id'] ?? ($admin['id'] ?? 0));
$isSuperAdmin = ($adminId === 1);
$usernameVal = e($me['username'] ?? ($admin['username'] ?? ''));
$nicknameVal = e($me['nickname'] ?? ($admin['nickname'] ?? ''));
$roleNameVal = '';
if (!empty($me['role_name'])) {
    $roleNameVal = e($me['role_name']);
}
?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>
<?php if ($success === 1): ?>
<div class="alert alert-success"><strong>✓</strong> 个人信息已更新。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>个人信息</h2>
        <p class="page-desc"><?php echo $isSuperAdmin ? '修改当前登录账号的密码（超级管理员用户名不可修改）' : '修改当前登录账号的用户名与密码'; ?></p>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>账号信息</h3>
    </div>
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('AdminProfile', 'save'); ?>" class="admin-form">
            <?php echo csrf_field(); ?>

            <div class="form-group">
                <label>账号</label>
                <div class="static-value">#<?php echo $adminId; ?><?php if ($roleNameVal !== ''): ?> · <?php echo $roleNameVal; ?><?php endif; ?></div>
            </div>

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
                <label>原密码</label>
                <input type="password" name="old_password" value=""
                       placeholder="修改密码时必填" maxlength="60" style="width:300px;">
                <span style="font-size:12px;color:#999;margin-left:8px;">仅修改密码时需要填写</span>
            </div>

            <div class="form-group">
                <label>
                    新密码
                    <span style="font-weight:normal;font-size:12px;color:#999;margin-left:6px;">留空则不修改密码</span>
                </label>
                <input type="password" name="new_password" value=""
                       placeholder="输入新密码" maxlength="60" style="width:300px;">
                <span style="display:block;font-size:12px;color:#999;margin-top:6px;">密码长度至少 8 位，且需包含大写字母、小写字母、数字、特殊符号中的至少两类</span>
            </div>

            <div class="form-group">
                <label>确认新密码</label>
                <input type="password" name="confirm_password" value=""
                       placeholder="再次输入新密码" maxlength="60" style="width:300px;">
            </div>

            <div class="form-actions">
                <button type="submit" class="btn" style="background:#1a73e8;">保存修改</button>
                <a href="<?php echo admin_url('Dashboard'); ?>" class="btn" style="background:#999;text-decoration:none;">返回控制台</a>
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
.alert-success { background: #f6ffed; border: 1px solid #b7eb8f; color: #389e0d; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 14px 20px; border-bottom: 1px solid #f0f0f0; background: #fafafa; }
.panel-header h3 { font-size: 15px; color: #333; margin: 0; }
.panel-body { padding: 20px; }

.admin-form .form-group { margin-bottom: 20px; }
.admin-form .form-group > label { display: block; font-size: 13px; color: #666; font-weight: 500; margin-bottom: 8px; }
.admin-form .form-group input[type=text],
.admin-form .form-group input[type=password] { padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; }
.admin-form .form-group input:focus { border-color: #1a73e8; outline: none; }
.admin-form .required { color: #ff4d4f; }
.admin-form .static-value { font-size: 14px; color: #333; padding: 8px 0; }

.form-actions { margin-top: 24px; display: flex; gap: 10px; align-items: center; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }
</style>
