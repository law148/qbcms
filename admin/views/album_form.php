<?php
/**
 * 相册插件后台 - 新建/编辑视图
 * @var array $album  相册数据（新建为空数组）
 * @var array $messages 一次性消息
 */
$isEdit = !empty($album) && !empty($album['id']);
?>
<div class="page-header">
    <h2><?php echo $isEdit ? '编辑相册' : '新建相册'; ?></h2>
    <p class="page-desc">填写相册基本信息，保存后进入图片管理上传图片。</p>
</div>

<?php if (!empty($messages['error'])): ?>
<div class="alert alert-error"><?php echo e($messages['error']); ?></div>
<?php endif; ?>

<div class="panel">
    <div class="panel-header">
        <h3><?php echo $isEdit ? '编辑「' . e($album['title']) . '」' : '基本信息'; ?></h3>
    </div>
    <div class="panel-body">
        <form method="post" action="index.php?c=Album&a=edit<?php echo $isEdit ? '&id=' . (int)$album['id'] : ''; ?>" class="form">
            <?php echo \csrf_field(); ?>

            <div class="form-group">
                <label>相册名称 <span style="color:#e74c3c;">*</span></label>
                <input type="text" name="title" value="<?php echo e($album['title'] ?? ''); ?>" style="width:100%;max-width:480px;" required placeholder="如：2026 年国庆出游">
            </div>

            <div class="form-group">
                <label>相册简介</label>
                <textarea name="description" rows="3" style="width:100%;max-width:480px;" placeholder="选填，一行文字简介"><?php echo e($album['description'] ?? ''); ?></textarea>
            </div>

            <div class="form-group">
                <label>封面图 URL</label>
                <input type="text" name="cover_image" value="<?php echo e($album['cover_image'] ?? ''); ?>" style="width:100%;max-width:480px;" placeholder="选填，留空则自动取相册第一张图片">
                <div class="hint">建议使用图片管理上传后获得的地址；留空时前台自动使用相册第一张图。</div>
            </div>

            <div class="form-group">
                <label>排序值</label>
                <input type="number" name="sort" value="<?php echo (int)($album['sort'] ?? 0); ?>" style="width:120px;">
                <div class="hint">数字越小越靠前，相同值按 ID 倒序。</div>
            </div>

            <div class="form-group">
                <label>
                    <input type="checkbox" name="is_private" value="1" <?php echo !empty($album['is_private']) ? 'checked' : ''; ?>>
                    私密相册（仅登录会员可见）
                </label>
            </div>

            <div class="form-group">
                <label>状态</label>
                <select name="status" style="width:160px;">
                    <option value="1" <?php echo empty($album['status']) || (int)$album['status'] === 1 ? 'selected' : ''; ?>>显示</option>
                    <option value="0" <?php echo isset($album['status']) && (int)$album['status'] === 0 ? 'selected' : ''; ?>>隐藏（下架）</option>
                </select>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?php echo $isEdit ? '保存修改' : '保存并前往图片管理'; ?></button>
                <a class="btn btn-default" href="index.php?c=Album&a=index">返回列表</a>
            </div>
        </form>
    </div>
</div>