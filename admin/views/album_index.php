<?php
/**
 * 相册插件后台 - 列表视图
 * @var array $albums  相册列表
 * @var array $messages 一次性消息
 */
?>
<div class="page-header">
    <h2>相册管理</h2>
    <p class="page-desc">管理网站相册：新建、编辑、删除相册，为相册上传图片。</p>
</div>

<?php if (!empty($messages['success'])): ?>
<div class="alert alert-success"><?php echo e($messages['success']); ?></div>
<?php endif; ?>
<?php if (!empty($messages['error'])): ?>
<div class="alert alert-error"><?php echo e($messages['error']); ?></div>
<?php endif; ?>

<div class="panel">
    <div class="panel-header">
        <h3>相册列表</h3>
        <a class="btn btn-primary" href="index.php?c=Album&a=edit">+ 新建相册</a>
    </div>
    <div class="panel-body" style="padding:0;">
        <?php if (empty($albums)): ?>
        <div class="empty-hint" style="text-align:center;padding:40px 0;color:#888;">
            <p style="font-size:14px;margin:0;">暂无相册，点击右上角「新建相册」开始创建</p>
        </div>
        <?php else: ?>
        <table class="data-table" style="margin-bottom:0;">
            <thead>
                <tr>
                    <th style="width:60px;">ID</th>
                    <th style="width:80px;">封面</th>
                    <th>相册名称</th>
                    <th style="width:90px;">图片数</th>
                    <th style="width:80px;">排序</th>
                    <th style="width:80px;">私密</th>
                    <th style="width:70px;">状态</th>
                    <th style="width:240px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($albums as $album): ?>
                <tr>
                    <td><?php echo (int)$album['id']; ?></td>
                    <td>
                        <?php if (!empty($album['cover_image'])): ?>
                        <img src="<?php echo e($album['cover_image']); ?>" style="width:64px;height:40px;object-fit:cover;border-radius:4px;border:1px solid #eee;">
                        <?php else: ?>
                        <span style="color:#ccc;">无</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <a href="index.php?c=Album&a=photos&album_id=<?php echo (int)$album['id']; ?>"><strong><?php echo e($album['title']); ?></strong></a>
                        <?php if (!empty($album['description'])): ?>
                        <div style="color:#999;font-size:12px;margin-top:2px;max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?php echo e($album['description']); ?></div>
                        <?php endif; ?>
                    </td>
                    <td><?php echo (int)$album['photo_count']; ?></td>
                    <td><?php echo (int)$album['sort']; ?></td>
                    <td><?php echo !empty($album['is_private']) ? '<span style="color:#c0392b;">私密</span>' : '<span style="color:#27ae60;">公开</span>'; ?></td>
                    <td><?php echo (int)$album['status'] === 1 ? '<span style="color:#27ae60;">显示</span>' : '<span style="color:#999;">隐藏</span>'; ?></td>
                    <td>
                        <a class="btn btn-sm" href="index.php?c=Album&a=photos&album_id=<?php echo (int)$album['id']; ?>">图片管理</a>
                        <a class="btn btn-sm" href="index.php?c=Album&a=edit&id=<?php echo (int)$album['id']; ?>">编辑</a>
                        <form method="post" action="index.php?c=Album&a=delete" style="display:inline;"
                              onsubmit="return confirm('确定删除相册「<?php echo e($album['title']); ?>」及其全部图片记录吗？');">
                            <?php echo \csrf_field(); ?>
                            <input type="hidden" name="id" value="<?php echo (int)$album['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-danger">删除</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<div class="panel" style="margin-top:20px;">
    <div class="panel-body">
        <div style="font-size:13px;color:#888;line-height:1.8;">
            <strong>使用说明：</strong><br>
            1. 前台地址：<code>/album.html</code>（封面墙）、<code>/album-{ID}.html</code>（相册详情）、<code>/photo-{ID}.html</code>（单图浏览）；<br>
            2. 主题中任意位置可用块标签 <code>{qbcms:album limit="4"}</code> 输出相册封面墙挂件；<br>
            3. 私密相册仅登录会员可见，未登录访问会提示登录；<br>
            4. 删除相册会同时删除其全部图片记录，请谨慎操作。
        </div>
    </div>
</div>