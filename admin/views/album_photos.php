<?php
/**
 * 相册插件后台 - 图片管理视图
 * 集成 KindEditor 上传（复用 qbcms 后台组件，水印遵循系统配置）
 * @var array $album   相册
 * @var array $photos  图片列表
 * @var array $messages 一次性消息
 */
?>
<div class="page-header">
    <h2>图片管理：<?php echo e($album['title']); ?></h2>
    <p class="page-desc">上传图片、调整排序、删除图片；上传走系统 KindEditor 组件，水印遵循系统配置。</p>
</div>

<?php if (!empty($messages['success'])): ?>
<div class="alert alert-success"><?php echo e($messages['success']); ?></div>
<?php endif; ?>
<?php if (!empty($messages['error'])): ?>
<div class="alert alert-error"><?php echo e($messages['error']); ?></div>
<?php endif; ?>

<div class="panel">
    <div class="panel-header">
        <h3>批量上传图片</h3>
    </div>
    <div class="panel-body">
        <button type="button" class="btn btn-primary" id="album-photo-upload">批量上传图片</button>
        <span class="hint" style="margin-left:10px;">可同时选择多张本地图片，上传后自动加入下方列表。</span>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>图片列表（<?php echo count($photos); ?> 张）</h3>
        <a class="btn btn-sm" href="index.php?c=Album&a=trash&album_id=<?php echo (int)$album['id']; ?>">回收站</a>
        <button type="button" class="btn btn-sm" id="album-photo-save-sort">保存排序</button>
        <button type="button" class="btn btn-sm btn-danger" id="album-photo-batch-del">删除所选</button>
    </div>
    <div class="panel-body" style="padding:0;">
        <!-- 表单常驻：空相册时仍保留 _token，供 JS 动态构造上传表单复用 -->
        <form method="post" id="album-photo-form" action="index.php?c=Album&a=photos&album_id=<?php echo (int)$album['id']; ?>" style="margin:0;">
            <?php echo \csrf_field(); ?>
            <input type="hidden" name="action" value="sort">
            <?php if (empty($photos)): ?>
            <div class="empty-hint" style="text-align:center;padding:40px 0;color:#888;">
                <p style="font-size:14px;margin:0;">本相册还没有图片，点击上方「上传图片」添加。</p>
            </div>
            <?php else: ?>
            <table class="data-table" style="margin-bottom:0;">
                <thead>
                    <tr>
                        <th style="width:32px;"><input type="checkbox" id="album-photo-checkall"></th>
                        <th style="width:60px;">ID</th>
                        <th style="width:110px;">缩略图</th>
                        <th>图片地址</th>
                        <th style="width:90px;">排序</th>
                        <th style="width:90px;">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($photos as $photo): ?>
                    <tr>
                        <td><input type="checkbox" name="photo_ids[]" value="<?php echo (int)$photo['id']; ?>" class="album-photo-check"></td>
                        <td><?php echo (int)$photo['id']; ?></td>
                        <td><img src="<?php echo e($photo['thumb_path'] ?: $photo['image_path']); ?>" style="width:90px;height:60px;object-fit:cover;border-radius:4px;border:1px solid #eee;"></td>
                        <td style="word-break:break-all;font-size:12px;color:#666;">
                            <?php echo e($photo['image_path']); ?>
                            <?php if ($photo['sort'] === 0 || $photo['sort'] === null): ?>
                            <br><span style="color:#e67e22;">（未设置排序，将排在末尾）</span>
                            <?php endif; ?>
                        </td>
                        <td><input type="number" name="photo_sorts[<?php echo (int)$photo['id']; ?>]" value="<?php echo (int)$photo['sort']; ?>" style="width:64px;"></td>
                        <td>
                            <a class="btn btn-sm btn-danger" href="javascript:;"
                               onclick="if(confirm('确定删除这张图片？')){document.getElementById('album-photo-del-<?php echo (int)$photo['id']; ?>').submit();}">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </form>
        <!-- 独立删除表单（避免嵌套在主表单内） -->
        <?php foreach ($photos as $photo): ?>
        <form method="post" id="album-photo-del-<?php echo (int)$photo['id']; ?>" action="index.php?c=Album&a=photos&album_id=<?php echo (int)$album['id']; ?>" style="display:none;">
            <?php echo \csrf_field(); ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="photo_ids[]" value="<?php echo (int)$photo['id']; ?>">
        </form>
        <?php endforeach; ?>
    </div>
</div>

<!-- KindEditor 组件（后台相对路径） -->
<link rel="stylesheet" href="assets/kindeditor/themes/default/default.css">
<script src="assets/kindeditor/kindeditor-all-min.js"></script>
<script src="assets/kindeditor/lang/zh-CN.js"></script>
<!-- 多图上传 HTML5 覆盖插件（替换内嵌 Flash/SWFUpload 实现） -->
<script src="assets/kindeditor/plugins/multiimage/multiimage.html5.js"></script>
<script>
(function() {
    var uploadBtn = document.getElementById('album-photo-upload');
    if (!uploadBtn) return;

    KindEditor.ready(function(K) {
        uploadBtn.onclick = function() {
            var editor = K.editor({
                uploadJson: 'assets/kindeditor/php/upload_json.php?subdir=album',
                fileManagerJson: 'assets/kindeditor/php/file_manager_json.php',
                allowFileManager: true
            });
            // 先加载 multiimage 插件，再打开批量上传对话框
            editor.loadPlugin('multiimage', function() {
                editor.plugin.multiImageDialog({
                    clickFn: function(urlList) {
                        if (!urlList || urlList.length === 0) return;
                        // 构造批量添加表单
                        var f = document.createElement('form');
                        f.method = 'post';
                        f.action = 'index.php?c=Album&a=photos&album_id=<?php echo (int)$album['id']; ?>';
                        var t = document.createElement('input');
                        t.type = 'hidden'; t.name = 'action'; t.value = 'add';
                        f.appendChild(t);
                        urlList.forEach(function(item) {
                            var u = document.createElement('input');
                            u.type = 'hidden'; u.name = 'photo_urls[]';
                            u.value = (typeof item === 'object' ? item.url : item);
                            f.appendChild(u);
                        });
                        // 追加 _token（从隐藏字段复制）
                        var tok = document.querySelector('#album-photo-form input[name="_token"]');
                        if (tok) {
                            var tk = document.createElement('input');
                            tk.type = 'hidden'; tk.name = '_token'; tk.value = tok.value;
                            f.appendChild(tk);
                        }
                        document.body.appendChild(f);
                        f.submit();
                    }
                });
            });
        };
    });

    // 全选
    var checkAll = document.getElementById('album-photo-checkall');
    if (checkAll) {
        checkAll.onclick = function() {
            var boxes = document.querySelectorAll('.album-photo-check');
            for (var i = 0; i < boxes.length; i++) boxes[i].checked = checkAll.checked;
        };
    }

    // 保存排序
    var saveSort = document.getElementById('album-photo-save-sort');
    if (saveSort) {
        saveSort.onclick = function() {
            var form = document.getElementById('album-photo-form');
            form.querySelector('input[name="action"]').value = 'sort';
            form.submit();
        };
    }

    // 批量删除
    var batchDel = document.getElementById('album-photo-batch-del');
    if (batchDel) {
        batchDel.onclick = function() {
            var boxes = document.querySelectorAll('.album-photo-check:checked');
            if (!boxes.length) { alert('请先勾选要删除的图片'); return; }
            if (!confirm('确定删除选中的 ' + boxes.length + ' 张图片吗？')) return;
            var form = document.getElementById('album-photo-form');
            form.querySelector('input[name="action"]').value = 'delete';
            form.submit();
        };
    }
})();
</script>