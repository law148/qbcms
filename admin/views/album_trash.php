<?php
/**
 * 相册插件后台 - 图片回收站视图
 * @var array $album   相册
 * @var array $photos  回收站图片列表
 * @var array $messages 一次性消息
 */
?>
<div class="page-header">
    <h2>图片回收站：<?php echo e($album['title']); ?></h2>
    <p class="page-desc">以下图片已被移入回收站，可选择恢复或彻底删除。</p>
</div>

<?php if (!empty($messages['success'])): ?>
<div class="alert alert-success"><?php echo e($messages['success']); ?></div>
<?php endif; ?>
<?php if (!empty($messages['error'])): ?>
<div class="alert alert-error"><?php echo e($messages['error']); ?></div>
<?php endif; ?>

<div class="panel">
    <div class="panel-header">
        <h3>回收站（<?php echo count($photos); ?> 张）</h3>
        <div>
            <a class="btn btn-sm" href="index.php?c=Album&a=photos&album_id=<?php echo (int)$album['id']; ?>">返回图片列表</a>
            <button type="button" class="btn btn-sm" id="album-trash-restore">恢复所选</button>
            <button type="button" class="btn btn-sm btn-danger" id="album-trash-purge">彻底删除</button>
        </div>
    </div>
    <div class="panel-body" style="padding:0;">
        <form method="post" id="album-trash-form" action="index.php?c=Album&a=trash&album_id=<?php echo (int)$album['id']; ?>" style="margin:0;">
            <?php echo \csrf_field(); ?>
            <input type="hidden" name="action" value="restore">
            <?php if (empty($photos)): ?>
            <div class="empty-hint" style="text-align:center;padding:40px 0;color:#888;">
                <p style="font-size:14px;margin:0;">回收站是空的。</p>
            </div>
            <?php else: ?>
            <table class="data-table" style="margin-bottom:0;">
                <thead>
                    <tr>
                        <th style="width:32px;"><input type="checkbox" id="album-trash-checkall"></th>
                        <th style="width:60px;">ID</th>
                        <th style="width:110px;">缩略图</th>
                        <th>图片地址</th>
                        <th style="width:140px;">删除时间</th>
                        <th style="width:120px;">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($photos as $photo): ?>
                    <tr>
                        <td><input type="checkbox" name="photo_ids[]" value="<?php echo (int)$photo['id']; ?>" class="album-trash-check"></td>
                        <td><?php echo (int)$photo['id']; ?></td>
                        <td><img src="<?php echo e($photo['thumb_path'] ?: $photo['image_path']); ?>" style="width:90px;height:60px;object-fit:cover;border-radius:4px;border:1px solid #eee;"></td>
                        <td style="word-break:break-all;font-size:12px;color:#666;"><?php echo e($photo['image_path']); ?></td>
                        <td><?php echo !empty($photo['deleted_at']) ? e($photo['deleted_at']) : '-'; ?></td>
                        <td>
                            <a class="btn btn-sm" href="javascript:;"
                               onclick="if(confirm('确定恢复这张图片？')){document.getElementById('album-trash-restore-<?php echo (int)$photo['id']; ?>').submit();}">恢复</a>
                            <a class="btn btn-sm btn-danger" href="javascript:;"
                               onclick="if(confirm('彻底删除后不可恢复，确定？')){document.getElementById('album-trash-purge-<?php echo (int)$photo['id']; ?>').submit();}">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </form>
        <!-- 独立单张操作表单（避免嵌套在批量表单内） -->
        <?php foreach ($photos as $photo): ?>
        <form method="post" id="album-trash-restore-<?php echo (int)$photo['id']; ?>" action="index.php?c=Album&a=trash&album_id=<?php echo (int)$album['id']; ?>" style="display:none;">
            <?php echo \csrf_field(); ?>
            <input type="hidden" name="action" value="restore">
            <input type="hidden" name="photo_ids[]" value="<?php echo (int)$photo['id']; ?>">
        </form>
        <form method="post" id="album-trash-purge-<?php echo (int)$photo['id']; ?>" action="index.php?c=Album&a=trash&album_id=<?php echo (int)$album['id']; ?>" style="display:none;">
            <?php echo \csrf_field(); ?>
            <input type="hidden" name="action" value="purge">
            <input type="hidden" name="photo_ids[]" value="<?php echo (int)$photo['id']; ?>">
        </form>
        <?php endforeach; ?>
    </div>
</div>

<script>
(function() {
    // 全选
    var checkAll = document.getElementById('album-trash-checkall');
    if (checkAll) {
        checkAll.onclick = function() {
            var boxes = document.querySelectorAll('.album-trash-check');
            for (var i = 0; i < boxes.length; i++) boxes[i].checked = checkAll.checked;
        };
    }

    // 批量恢复
    var btnRestore = document.getElementById('album-trash-restore');
    if (btnRestore) {
        btnRestore.onclick = function() {
            var boxes = document.querySelectorAll('.album-trash-check:checked');
            if (!boxes.length) { alert('请先勾选要恢复的图片'); return; }
            if (!confirm('确定恢复选中的 ' + boxes.length + ' 张图片吗？')) return;
            var form = document.getElementById('album-trash-form');
            form.querySelector('input[name="action"]').value = 'restore';
            form.submit();
        };
    }

    // 批量彻底删除
    var btnPurge = document.getElementById('album-trash-purge');
    if (btnPurge) {
        btnPurge.onclick = function() {
            var boxes = document.querySelectorAll('.album-trash-check:checked');
            if (!boxes.length) { alert('请先勾选要彻底删除的图片'); return; }
            if (!confirm('彻底删除后不可恢复，确定删除选中的 ' + boxes.length + ' 张图片吗？')) return;
            var form = document.getElementById('album-trash-form');
            form.querySelector('input[name="action"]').value = 'purge';
            form.submit();
        };
    }
})();
</script>
