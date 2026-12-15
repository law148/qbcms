<?php
/**
 * 轮播图管理列表视图
 *
 * @var array  $list
 * @var int    $total
 * @var int    $totalPages
 * @var int    $page
 * @var int    $pageSize
 * @var string $keyword
 * @var array  $admin
 */

$saved = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');

if (!function_exists('slider_type_text')) {
    function slider_type_text($t) {
        return $t === 'article' ? '文章轮播' : '独立轮播';
    }
}
if (!function_exists('slider_status_text')) {
    function slider_status_text($s) {
        return $s == 1 ? '<span class="badge badge-success">已启用</span>' : '<span class="badge badge-muted">已停用</span>';
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>✓ 操作成功！</strong></div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong></div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>轮播图管理</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 个轮播</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Slider', 'create'); ?>" class="btn btn-primary">+ 添加轮播</a>
    </div>
</div>

<!-- 筛选栏 -->
<div class="filter-bar">
    <form method="get" action="<?php echo admin_url('Slider'); ?>">
        <input type="hidden" name="c" value="Slider">
        <input type="hidden" name="a" value="index">
        <input type="text" name="keyword" value="<?php echo e($keyword); ?>" placeholder="搜索轮播名称..." class="search-input">
        <button type="submit" class="btn btn-secondary">搜索</button>
        <?php if (!empty($keyword)): ?>
        <a href="<?php echo admin_url('Slider'); ?>" class="btn btn-link">重置</a>
        <?php endif; ?>
    </form>
    <div style="display:flex;align-items:center;gap:4px;font-size:13px;color:#666;">
        <label style="font-size:13px;color:#666;">每页</label>
        <select class="form-select-inline" onchange="location.href='<?php echo admin_url("Slider","index",["keyword"=>urlencode($keyword)]); ?>&pageSize='+this.value">
            <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
            <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
            <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
            <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
        </select>
        <label style="font-size:13px;color:#666;">条</label>
    </div>
</div>

<!-- 列表 -->
<div class="panel">
    <div class="panel-body" style="padding: 0;">
        <table class="data-table" id="sliderTable">
            <thead>
                <tr>
                    <th style="width: 60px;">ID</th>
                    <th>名称</th>
                    <th style="width: 100px;">类型</th>
                    <th style="width: 120px;">尺寸</th>
                    <th style="width: 80px;">数量</th>
                    <th style="width: 80px;">状态</th>
                    <th style="width: 200px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="7" style="text-align: center; padding: 40px; color: #999;">
                        暂无轮播图，<a href="<?php echo admin_url('Slider', 'create'); ?>">立即添加</a>
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <tr data-id="<?php echo (int)$row['id']; ?>">
                        <td style="text-align: center;"><?php echo (int)$row['id']; ?></td>
                        <td>
                            <strong><?php echo e($row['name']); ?></strong>
                            <br><span style="color:#999;font-size:12px;">标签: <code style="background:#f5f5f5;padding:2px 6px;border-radius:3px;">{qbcms:slider name="<?php echo e($row['name']); ?>"}</code> <code style="background:#f5f5f5;padding:2px 6px;border-radius:3px;">{qbcms:slider id="<?php echo (int)$row['id']; ?>"}</code></span>
                        </td>
                        <td><?php echo slider_type_text($row['type']); ?></td>
                        <td><?php echo (int)$row['width'] ?: '自适应'; ?> x <?php echo (int)$row['height']; ?></td>
                        <td>
                            <?php if (($row['type'] ?? 'custom') === 'article'): ?>
                            <span title="按配置自动取文章">自动 <?php echo (int)$row['num']; ?> 张</span>
                            <?php else: ?>
                            <?php echo (int)($row['items_count'] ?? 0); ?> 张
                            <?php endif; ?>
                        </td>
                        <td><?php echo slider_status_text((int)$row['status']); ?></td>
                        <td style="white-space: nowrap;">
                            <a href="javascript:;" onclick="previewSlider(<?php echo (int)$row['id']; ?>)" class="btn btn-sm">预览</a>
                            <a href="<?php echo admin_url('Slider', 'edit', ['id' => $row['id']]); ?>" class="btn btn-sm">编辑</a>
                            <a href="<?php echo admin_url('Slider', 'delete', ['id' => $row['id']]); ?>" class="btn btn-sm btn-danger" onclick="return confirm('确定删除该轮播？')">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 分页 -->
<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php if ($page > 1): ?>
    <a href="<?php echo admin_url('Slider', 'index', ['page' => 1, 'keyword' => $keyword, 'pageSize' => $pageSize]); ?>" class="page-link">首页</a>
    <a href="<?php echo admin_url('Slider', 'index', ['page' => $page - 1, 'keyword' => $keyword, 'pageSize' => $pageSize]); ?>" class="page-link">上一页</a>
    <?php endif; ?>
    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++): ?>
    <a href="<?php echo admin_url('Slider', 'index', ['page' => $i, 'keyword' => $keyword, 'pageSize' => $pageSize]); ?>"
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>
    <?php if ($page < $totalPages): ?>
    <a href="<?php echo admin_url('Slider', 'index', ['page' => $page + 1, 'keyword' => $keyword, 'pageSize' => $pageSize]); ?>" class="page-link">下一页</a>
    <a href="<?php echo admin_url('Slider', 'index', ['page' => $totalPages, 'keyword' => $keyword, 'pageSize' => $pageSize]); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<!-- 预览弹窗 -->
<div id="previewModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.7);z-index:9999;justify-content:center;align-items:center;">
    <div style="background:#fff;border-radius:8px;max-width:90%;max-height:90%;overflow:auto;position:relative;">
        <div style="padding:15px 20px;border-bottom:1px solid #eee;display:flex;justify-content:space-between;align-items:center;">
            <h3 style="margin:0;font-size:16px;">轮播预览</h3>
            <button onclick="closePreview()" style="background:none;border:none;font-size:20px;cursor:pointer;">&times;</button>
        </div>
        <div id="previewContent" style="padding:20px;min-width:300px;min-height:200px;">
            <p style="text-align:center;color:#999;">加载中...</p>
        </div>
    </div>
</div>

<!-- 引入 Swiper -->
<link rel="stylesheet" href="/static/vendor/swiper/swiper-bundle.min.css">
<script src="/static/vendor/swiper/swiper-bundle.min.js"></script>

<script>
function previewSlider(id) {
    var modal = document.getElementById('previewModal');
    var content = document.getElementById('previewContent');
    modal.style.display = 'flex';
    content.innerHTML = '<p style="text-align:center;color:#999;">加载中...</p>';

    fetch('<?php echo admin_url("Slider", "preview"); ?>&id=' + id)
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                content.innerHTML = data.html;
                // 初始化 Swiper
                setTimeout(function() {
                    var swiperEl = content.querySelector('.swiper');
                    var effect = swiperEl.getAttribute('data-effect') || 'slide';
                    var autoplay = swiperEl.getAttribute('data-autoplay') === 'true';
                    new Swiper(swiperEl, {
                        loop: true,
                        effect: effect,
                        autoplay: autoplay ? { delay: 3000, disableOnInteraction: false } : false,
                        pagination: { el: '.swiper-pagination', clickable: true },
                        navigation: { nextEl: '.swiper-button-next', prevEl: '.swiper-button-prev' }
                    });
                }, 100);
            } else {
                content.innerHTML = '<p style="text-align:center;color:#c00;">' + (data.message || '加载失败') + '</p>';
            }
        })
        .catch(err => {
            content.innerHTML = '<p style="text-align:center;color:#c00;">请求失败: ' + err.message + '</p>';
        });
}

function closePreview() {
    document.getElementById('previewModal').style.display = 'none';
    // 销毁 swiper 实例
    var swipers = document.querySelectorAll('.swiper');
    swipers.forEach(function(el) {
        if (el.swiper) el.swiper.destroy(true, true);
    });
}

// 点击遮罩关闭
document.getElementById('previewModal').addEventListener('click', function(e) {
    if (e.target === this) closePreview();
});
</script>