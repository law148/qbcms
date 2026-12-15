<?php
/**
 * 自定义标签列表视图（L3）
 *
 * 接收变量：
 * @var array  $tagList    当前页标签列表
 * @var int    $total      总数
 * @var int    $totalPages 总页数
 * @var int    $page       当前页
 * @var int    $pageSize   每页条数
 * @var string $keyword    搜索关键词
 * @var array  $admin      管理员信息
 */

$saved   = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');

if (!function_exists('ct_page_url')) {
    function ct_page_url($page, $pageSize = 0, $keyword = '') {
        $params = ['page' => $page];
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        if ($keyword !== '') $params['keyword'] = $keyword;
        return admin_url('CustomTag', 'index', $params);
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>操作成功！</strong> 自定义标签已保存，前台缓存已同步清除。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>删除成功！</strong> 自定义标签及对应缓存已清除。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>自定义标签</h2>
        <p class="page-desc">「自定义标签」按数据源取内容（数据源 + 条件 + 循环体模板），「自定义内容」在后台存一段可直接修改的 HTML；前台都用 {qbcms:custom name="标识"} 引用。共 <?php echo (int)$total; ?> 条。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('TagGuide'); ?>" class="btn btn-default">标签手册</a>
        <a href="<?php echo admin_url('TagGenerator'); ?>" class="btn btn-default">标签生成器</a>
        <a href="<?php echo admin_url('CustomTag', 'create'); ?>" class="btn btn-primary">+ 新建自定义标签</a>
        <a href="<?php echo admin_url('CustomTag', 'create', ['type' => 'html']); ?>" class="btn btn-primary">+ 新建自定义内容</a>
    </div>
</div>

<!-- 搜索 + 分页条数 -->
<div class="panel">
    <div class="panel-body" style="padding:14px 20px;display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center;">
        <form method="get" action="<?php echo admin_url('CustomTag', 'index'); ?>" style="display:flex;gap:8px;align-items:center;margin:0;">
            <input type="hidden" name="c" value="CustomTag">
            <input type="hidden" name="a" value="index">
            <input type="text" name="keyword" value="<?php echo e($keyword); ?>" placeholder="搜索标签名称/描述…"
                   style="min-width:220px;padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;">
            <button type="submit" class="btn btn-primary">搜索</button>
            <?php if ($keyword !== ''): ?>
            <a href="<?php echo admin_url('CustomTag', 'index'); ?>" class="btn-mini">清除</a>
            <?php endif; ?>
        </form>
        <div style="display:flex;align-items:center;gap:4px;font-size:13px;color:#666;">
            <label>每页</label>
            <select class="form-select-inline" onchange="location.href='<?php echo admin_url('CustomTag','index'); ?>&pageSize='+this.value<?php echo $keyword !== '' ? "+'&keyword='+encodeURIComponent('".e($keyword)."')" : ''; ?>">
                <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
                <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
                <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
                <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
            </select>
            <label>条</label>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>自定义标签列表（共 <?php echo (int)$total; ?> 个）</h3>
    </div>
    <div class="panel-body" style="padding:0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:40px;">ID</th>
                    <th style="width:180px;">标签名称</th>
                    <th>说明</th>
                    <th style="width:120px;">类型</th>
                    <th style="width:80px;">数量</th>
                    <th style="width:90px;">缓存(秒)</th>
                    <th style="width:80px;">状态</th>
                    <th style="width:130px;">前台调用</th>
                    <th style="width:150px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($tagList)): ?>
                <tr>
                    <td colspan="9" style="text-align:center;padding:40px;color:#999;">
                        暂无内容，点击右上角「新建自定义标签」或「新建自定义内容」创建第一个
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($tagList as $tag): ?>
                    <tr>
                        <td style="text-align:center;"><?php echo (int)$tag['id']; ?></td>
                        <td><code style="background:#eef2ff;color:#4A6CF7;padding:2px 8px;border-radius:3px;font-size:13px;"><?php echo e($tag['tag_name']); ?></code></td>
                        <td><?php echo e($tag['tag_desc']); ?></td>
                        <td>
                            <?php
                            $sources = \model\CustomTagModel::dataSources();
                            $label = $sources[$tag['data_source']]['label'] ?? $tag['data_source'];
                            ?>
                            <span class="badge" style="background:#f0f0f0;color:#555;"><?php echo e($label); ?></span>
                        </td>
                        <td style="text-align:center;"><?php echo $tag['data_source'] === 'html' ? '—' : (int)$tag['limit_num']; ?></td>
                        <td style="text-align:center;"><?php echo (int)$tag['cache_time']; ?></td>
                        <td style="text-align:center;">
                            <form method="post" action="<?php echo admin_url('CustomTag', 'index', ['toggle' => $tag['id'], 'page' => $page, 'pageSize' => $pageSize]); ?>" style="display:inline"
                                  onsubmit="return confirm('确定要<?php echo (int)$tag['status'] === 1 ? '停用' : '启用'; ?>标签「<?php echo e($tag['tag_name']); ?>」吗？');">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="badge" style="background:<?php echo (int)$tag['status'] === 1 ? '#f0fff0;color:#52c41a;' : '#f5f5f5;color:#999;'; ?>border:none;cursor:pointer;">
                                    <?php echo (int)$tag['status'] === 1 ? '启用' : '停用'; ?>
                                </button>
                            </form>
                        </td>
                        <td><code style="background:#f5f5f5;color:#d46b08;padding:2px 6px;border-radius:3px;font-size:12px;">{qbcms:custom name="&quot;<?php echo e($tag['tag_name']); ?>&quot;"}</code></td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('CustomTag', 'edit', ['id' => $tag['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('CustomTag', 'delete', ['id' => $tag['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除自定义标签「<?php echo e($tag['tag_name']); ?>」吗？\n前台引用该标签的位置将变为空。');">删除</a>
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
    <a href="<?php echo ct_page_url(1, $pageSize, $keyword); ?>" class="page-link">首页</a>
    <a href="<?php echo ct_page_url($page - 1, $pageSize, $keyword); ?>" class="page-link">上一页</a>
    <?php endif; ?>
    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo ct_page_url($i, $pageSize, $keyword); ?>" class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>
    <?php if ($page < $totalPages): ?>
    <a href="<?php echo ct_page_url($page + 1, $pageSize, $keyword); ?>" class="page-link">下一页</a>
    <a href="<?php echo ct_page_url($totalPages, $pageSize, $keyword); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<style>
.page-header { display:flex;justify-content:space-between;align-items:center;margin-bottom:20px; }
.page-header h2 { font-size:20px;color:#333;margin-bottom:4px; }
.page-header .page-desc { font-size:13px;color:#999; }
.page-header-right { display:flex;gap:8px; }

.alert { padding:12px 16px;border-radius:4px;margin-bottom:20px;font-size:14px; }
.alert-success { background:#f0fff0;border:1px solid #b7eb8f;color:#389e0d; }

.panel { background:#fff;border:1px solid #e8e8e8;border-radius:6px;margin-bottom:20px;overflow:hidden; }
.panel-header { padding:12px 20px;background:#fafafa;border-bottom:1px solid #e8e8e8; }
.panel-header h3 { font-size:15px;color:#333;margin:0; }
.panel-body { padding:20px; }

.data-table { width:100%;border-collapse:collapse; }
.data-table th { background:#fafafa;padding:10px 12px;text-align:left;font-size:13px;color:#666;font-weight:500;border-bottom:1px solid #e8e8e8; }
.data-table td { padding:10px 12px;font-size:14px;color:#333;border-bottom:1px solid #f0f0f0; }
.data-table tbody tr:hover { background:#f7f9fc; }

.badge { display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;line-height:1.6; }

.btn { padding:8px 16px;font-size:14px;border-radius:4px;cursor:pointer;text-decoration:none;display:inline-block;border:1px solid transparent; }
.btn-primary { background:#4A6CF7;border-color:#4A6CF7;color:#fff; }
.btn-primary:hover { background:#3B5AEC; }
.btn-default { background:#fff;border-color:#ddd;color:#555; }
.btn-default:hover { border-color:#4A6CF7;color:#4A6CF7; }
.btn-mini, .btn-danger-mini { display:inline-block;padding:3px 10px;font-size:12px;border-radius:3px;text-decoration:none;margin-right:4px;border:1px solid #ddd;color:#555;background:#fff; }
.btn-mini:hover { border-color:#4A6CF7;color:#4A6CF7; }
.btn-danger-mini { color:#ff4d4f;border-color:#ffccc7; }
.btn-danger-mini:hover { background:#fff2f0; }
.td-actions { white-space:nowrap; }
</style>