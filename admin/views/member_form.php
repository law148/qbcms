<?php
/**
 * 会员表单视图（创建/编辑共用）
 *
 * 接收变量：
 * @var bool   $isEdit       是否为编辑模式
 * @var array  $member        编辑时的会员数据
 * @var array  $categories    全部栏目列表
 * @var array  $selectedCats  已选中的栏目 ID
 * @var string $error          错误信息
 * @var array  $formData      POST 回填数据（验证失败时）
 * @var array  $roles         会员角色列表
 * @var array  $admin         管理员信息
 */

// 取值辅助函数：优先使用 POST 回填，其次使用会员数据
$display_name = $formData['display_name'] ?? ($member['display_name'] ?? '');
$email        = $formData['email'] ?? ($member['email'] ?? '');
$phone        = $formData['phone'] ?? ($member['phone'] ?? '');
$qq           = $formData['qq'] ?? ($member['qq'] ?? '');
$wechat       = $formData['wechat'] ?? ($member['wechat'] ?? '');
$status       = $formData['status'] ?? ($member['status'] ?? 1);
$username     = $isEdit ? ($member['username'] ?? '') : ($formData['username'] ?? '');
$gender       = $formData['gender'] ?? ($member['gender'] ?? 0);
$address      = $formData['address'] ?? ($member['address'] ?? '');
$avatarPath   = $member['avatar'] ?? '';
$roleId       = $formData['role_id'] ?? ($member['role_id'] ?? 0);

$formAction = $isEdit
    ? admin_url('Member', 'edit', ['id' => $member['id'] ?? 0])
    : admin_url('Member', 'create');

// 投稿栏目权限区块的显隐：跟随所选会员角色是否具备投稿（contribution）权限
$roleHasContribution = [];
foreach ((isset($roles) && is_array($roles)) ? $roles : [] as $roleRow) {
    $rolePerms = \model\MemberRoleModel::parsePermissions($roleRow['permissions'] ?? '');
    $roleHasContribution[(int)$roleRow['id']] = in_array('*', $rolePerms, true)
        || in_array('contribution', $rolePerms, true);
}
$contribBlockVisible = !empty($roleHasContribution[(int)$roleId]);
?>

<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($error); ?></div>
<?php endif; ?>

<div class="page-header">
    <h2><?php echo $isEdit ? '编辑会员' : '添加会员'; ?></h2>
    <p class="page-desc"><?php echo $isEdit ? '修改会员资料和投稿栏目权限' : '创建新会员账号'; ?></p>
</div>

<form method="post" action="<?php echo $formAction; ?>" enctype="multipart/form-data" class="member-form">

    <!-- ===== 基本信息 ===== -->
    <div class="panel">
        <div class="panel-body">
            <div class="form-group">
                <label>用户名 <span class="required">*</span></label>
                <input type="text" name="username" value="<?php echo e($username); ?>"
                       placeholder="3-30 个字符" required maxlength="30"
                       <?php echo $isEdit ? 'readonly' : ''; ?>
                       style="width: 100%; padding: 8px 12px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px;">
                <?php if ($isEdit): ?>
                <p class="form-hint">用户名创建后不可修改</p>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label>显示名</label>
                <input type="text" name="display_name" value="<?php echo e($display_name); ?>"
                       placeholder="留空则默认使用用户名" maxlength="50"
                       style="width: 100%; padding: 8px 12px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px;">
            </div>

            <div class="form-group avatar-group">
                <label><?php echo $isEdit ? '当前头像' : '头像'; ?></label>
                <div class="avatar-row">
                    <div class="avatar-block">
                        <div class="avatar-label">头像</div>
                        <div class="avatar-img current">
                            <?php if ($isEdit && !empty($avatarPath)): ?>
                            <img src="<?php echo e($avatarPath); ?>" alt="头像" style="width:100%;height:100%;object-fit:cover;border-radius:50%;">
                            <?php elseif ($isEdit): ?>
                            <div class="member-avatar-text" style="width:80px;height:80px;font-size:32px;background:#1a73e8;color:#fff;display:flex;align-items:center;justify-content:center;border-radius:50%;">&#128100;</div>
                            <?php else: ?>
                            <div class="member-avatar-text" style="width:80px;height:80px;font-size:32px;background:#1a73e8;color:#fff;display:flex;align-items:center;justify-content:center;border-radius:50%;">&#128100;</div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="avatar-block avatar-block-btn">
                        <div class="avatar-label" style="visibility:hidden;">选择图片</div>
                        <input type="file" name="avatar" id="avatarInput" accept="image/jpeg,image/png,image/gif,image/webp" class="avatar-input-file">
                    </div>
                    <div class="avatar-block">
                        <div class="avatar-label">预览</div>
                        <div class="avatar-preview-box" id="avatarPreviewBox">
                            <img id="avatarPreviewImg" alt="预览">
                        </div>
                    </div>
                </div>
                <p class="form-hint">支持 jpg/png/gif/webp，最大 2MB，留空不修改</p>
            </div>

            <div class="form-group">
                <label>密码 <?php echo $isEdit ? '<span class="form-hint-inline">（留空不修改）</span>' : '<span class="required">*</span>'; ?></label>
                <input type="password" name="password"
                       placeholder="<?php echo $isEdit ? '留空则不修改密码' : '至少8位，含两类字符'; ?>"
                       <?php echo $isEdit ? '' : 'required'; ?> minlength="8"
                       style="width: 100%; padding: 8px 12px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px;">
            </div>

            <div class="form-row">
                <div class="form-col" style="flex: 1;">
                    <div class="form-group">
                        <label>邮箱</label>
                        <input type="email" name="email" value="<?php echo e($email); ?>"
                               placeholder="选填" maxlength="100"
                               style="width: 100%; padding: 8px 12px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px;">
                    </div>
                </div>
                <div class="form-col" style="flex: 1;">
                    <div class="form-group">
                        <label>电话</label>
                        <input type="text" name="phone" value="<?php echo e($phone); ?>"
                               placeholder="选填" maxlength="20"
                               style="width: 100%; padding: 8px 12px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px;">
                    </div>
                </div>
            </div>

            <div class="form-row">
                <div class="form-col" style="flex: 1;">
                    <div class="form-group">
                        <label>QQ号</label>
                        <input type="text" name="qq" value="<?php echo e($qq); ?>"
                               placeholder="选填" maxlength="15"
                               style="width: 100%; padding: 8px 12px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px;">
                    </div>
                </div>
                <div class="form-col" style="flex: 1;">
                    <div class="form-group">
                        <label>微信号</label>
                        <input type="text" name="wechat" value="<?php echo e($wechat); ?>"
                               placeholder="选填" maxlength="50"
                               style="width: 100%; padding: 8px 12px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px;">
                    </div>
                </div>
            </div>

            <div class="form-row">
                <div class="form-col" style="flex: 1;">
                    <div class="form-group">
                        <label>性别</label>
                        <select name="gender" style="width: 100%; padding: 8px 12px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px;">
                            <option value="0" <?php echo ((int)$gender === 0) ? 'selected' : ''; ?>>保密</option>
                            <option value="1" <?php echo ((int)$gender === 1) ? 'selected' : ''; ?>>男</option>
                            <option value="2" <?php echo ((int)$gender === 2) ? 'selected' : ''; ?>>女</option>
                        </select>
                    </div>
                </div>
                <div class="form-col" style="flex: 1;">
                    <div class="form-group">
                        <label>状态</label>
                        <select name="status" style="width: 100%; padding: 8px 12px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px;">
                            <option value="1" <?php echo ((int)$status === 1) ? 'selected' : ''; ?>>正常</option>
                            <option value="0" <?php echo ((int)$status === 0) ? 'selected' : ''; ?>>禁用</option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="form-group">
                <label>会员角色</label>
                <select name="role_id" style="width: 100%; padding: 8px 12px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px;">
                    <option value="0" <?php echo ((int)$roleId === 0) ? 'selected' : ''; ?>>-- 未分配角色 --</option>
                    <?php if (!empty($roles)): ?>
                        <?php foreach ($roles as $role): ?>
                        <option value="<?php echo (int)$role['id']; ?>" <?php echo ((int)$roleId === (int)$role['id']) ? 'selected' : ''; ?>>
                            <?php echo e($role['name']); ?>
                            <?php if ($role['status'] == 0): ?> (禁用)<?php endif; ?>
                        </option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
                <p class="form-hint">角色控制会员可使用的前台功能（投稿、评论、留言等），未分配则无前台功能权限</p>
            </div>

            <div class="form-group">
                <label>地址</label>
                <input type="text" name="address" value="<?php echo e($address); ?>"
                       placeholder="选填" maxlength="255"
                       style="width: 100%; padding: 8px 12px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px;">
            </div>
        </div>
    </div>

    <!-- ===== 投稿栏目权限（所选角色不具备投稿权限时隐藏；隐藏只改显示，控件仍会提交） ===== -->
    <div class="panel" id="contribCatsPanel"<?php echo $contribBlockVisible ? '' : ' style="display:none;"'; ?>>
        <div class="panel-body">
            <h3 class="section-title">投稿栏目权限</h3>
            <p class="section-desc">勾选该会员可以投稿的栏目（不勾选则无法投稿）</p>

            <div class="category-checkbox-list">
                <?php if (empty($categories)): ?>
                <p class="empty-hint">暂无栏目，请先在栏目管理中创建</p>
                <?php else: ?>
                    <?php foreach ($categories as $cat): ?>
                    <?php $checked = in_array((int)$cat['id'], array_map('intval', $selectedCats)); ?>
                    <label class="category-checkbox-item">
                        <input type="checkbox" name="categories[]" value="<?php echo (int)$cat['id']; ?>" <?php echo $checked ? 'checked' : ''; ?>>
                        <span><?php echo e($cat['name']); ?></span>
                    </label>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ===== 操作按钮 ===== -->
    <div class="form-actions">
        <button type="submit" class="btn-primary"><?php echo $isEdit ? '保存修改' : '创建会员'; ?></button>
        <a href="<?php echo admin_url('Member'); ?>" class="btn-default">返回列表</a>
    </div>

</form>

<script>
(function() {
    var input = document.getElementById('avatarInput');
    var box = document.getElementById('avatarPreviewBox');
    var img = document.getElementById('avatarPreviewImg');
    if (!input || !box || !img) return;
    box.style.display = 'none';
    input.addEventListener('change', function() {
        var file = input.files[0];
        if (!file) { box.style.display = 'none'; return; }
        if (!file.type.match(/^image\/(jpeg|png|gif|webp)$/i)) { box.style.display = 'none'; return; }
        var reader = new FileReader();
        reader.onload = function(e) {
            img.src = e.target.result;
            box.style.display = 'inline-block';
        };
        reader.readAsDataURL(file);
    });
})();
</script>

<script>
// ===== 投稿栏目权限区块：随所选会员角色即时显隐 =====
(function () {
    var roleSel = document.querySelector('select[name="role_id"]');
    var panel = document.getElementById('contribCatsPanel');
    if (!roleSel || !panel) { return; }
    var map = <?php echo json_encode($roleHasContribution, JSON_UNESCAPED_UNICODE); ?>;
    function sync() {
        panel.style.display = map[String(roleSel.value)] ? '' : 'none';
    }
    roleSel.addEventListener('change', sync);
    sync();
})();
</script>

<style>
.page-header { margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; }
.panel-body { padding: 20px; }

.form-group { margin-bottom: 16px; }
.form-group label { display: block; margin-bottom: 6px; font-size: 14px; color: #333; font-weight: 500; }
.avatar-group .form-group label { display: block; }
.avatar-row { display: flex; align-items: flex-start; gap: 20px; flex-wrap: wrap; }
.avatar-block { display: flex; flex-direction: column; align-items: flex-start; gap: 8px; }
.avatar-label { font-size: 13px; font-weight: 500; color: #555; line-height: 1; }
.avatar-img.current .member-avatar-img, .avatar-img.current .member-avatar-text { width: 80px; height: 80px; border-radius: 50%; }
.avatar-preview-box { display: none; position: relative; border: 2px solid #ddd; overflow: hidden; background: #fafafa; width: 80px; height: 80px; border-radius: 50%; }
.avatar-preview-box img { width: 100%; height: 100%; object-fit: cover; border-radius: 50%; display: block; }
.avatar-input-file { font-size: 13px; border: none; cursor: pointer; width: auto; color: transparent; }
.avatar-input-file::file-selector-button { color: #333; cursor: pointer; }
.form-hint { font-size: 12px; color: #999; margin-top: 4px; }
.form-hint-inline { font-size: 12px; color: #999; font-weight: normal; }
.required { color: #ff4d4f; }

.form-row { display: flex; gap: 16px; }
.form-col { flex: 1; }

.section-title { font-size: 16px; color: #333; margin-bottom: 8px; }
.section-desc { font-size: 13px; color: #999; margin-bottom: 16px; }

.category-checkbox-list { display: flex; flex-wrap: wrap; gap: 12px; }
.category-checkbox-item { display: inline-flex; align-items: center; padding: 8px 14px; border: 1px solid #e8e8e8; border-radius: 4px; cursor: pointer; font-size: 14px; }
.category-checkbox-item:hover { border-color: #4A6CF7; }
.category-checkbox-item input { margin-right: 6px; }
.empty-hint { color: #999; font-size: 14px; padding: 20px 0; text-align: center; }

.form-actions { display: flex; gap: 12px; margin-top: 20px; }
.btn-primary { display: inline-block; padding: 8px 24px; font-size: 14px; border-radius: 4px; text-decoration: none; background: #4A6CF7; color: #fff; border: none; cursor: pointer; }
.btn-primary:hover { background: #3b5de7; }
.btn-default { display: inline-block; padding: 8px 24px; font-size: 14px; border-radius: 4px; text-decoration: none; background: #fff; color: #666; border: 1px solid #ddd; }
.btn-default:hover { border-color: #4A6CF7; color: #4A6CF7; }
</style>
