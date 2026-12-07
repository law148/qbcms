<?php
/**
 * 标签手册视图（L1）
 *
 * 接收变量：
 * @var array  $registry   标签元数据列表（来自 View::getTagRegistry()）
 * @var array  $categories 全部分类
 * @var string $keyword    搜索关键词
 * @var string $category   选中分类
 * @var array  $admin      管理员信息
 */

// 分类 badge 颜色映射
$catColors = [
    '文章'     => ['#e6f7e6', '#389e0d'],
    '栏目'     => ['#e6f0ff', '#1d39c4'],
    '内容模块' => ['#fff7e6', '#d46b08'],
    '互动'     => ['#f9f0ff', '#722ed1'],
    '自定义'   => ['#fff0f6', '#eb2f96'],
    '动态内容' => ['#e6fffb', '#08979c'],
    '语法'     => ['#f0f0f0', '#595959'],
];

$modelLabels = [
    'article'    => '文章',
    'category'   => '栏目',
    'page'       => '单页',
    'topic'      => '专题',
    'guestbook'  => '留言板',
    'global'     => '全局',
    'content'    => '动态内容',
    'syntax'     => '语法',
];
?>

<div class="page-header">
    <div class="page-header-left">
        <h2>模板标签手册</h2>
        <p class="page-desc">内置模板标签与语法说明，共 <?php echo count($registry); ?> 项。元数据由模板引擎自动注册，与前台渲染逻辑保持一致。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('TagGenerator'); ?>" class="btn btn-primary">标签生成器</a>
        <a href="<?php echo admin_url('CustomTag'); ?>" class="btn btn-default">自定义标签</a>
    </div>
</div>

<!-- 搜索筛选 -->
<div class="panel">
    <div class="panel-body" style="padding:16px 20px;">
        <form method="get" action="<?php echo admin_url('TagGuide', 'index'); ?>" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:0;">
            <input type="hidden" name="c" value="TagGuide">
            <input type="hidden" name="a" value="index">
            <input type="text" name="keyword" value="<?php echo e($keyword); ?>" placeholder="搜索标签名 / 描述 / 参数…"
                   style="min-width:240px;padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;">
            <select name="category" style="padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;background:#fff;">
                <option value="">全部分类</option>
                <?php foreach ($categories as $c): ?>
                <option value="<?php echo e($c); ?>" <?php echo $category === $c ? 'selected' : ''; ?>><?php echo e($c); ?></option>
                <?php endforeach; ?>
            </select>
            <select name="model" style="padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;background:#fff;">
                <option value="">全部维度</option>
                <?php foreach ($modelList as $m): ?>
                <?php $ml = $modelLabels[$m] ?? $m; ?>
                <option value="<?php echo e($m); ?>" <?php echo $model === $m ? 'selected' : ''; ?>><?php echo e($ml); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary">搜索</button>
            <?php if ($keyword !== '' || $category !== '' || $model !== ''): ?>
            <a href="<?php echo admin_url('TagGuide', 'index'); ?>" class="btn-mini">清除筛选</a>
            <?php endif; ?>
        </form>
    </div>
</div>

<!-- ===== 自定义模型栏目的调用代码 ===== -->
<div class="panel">
    <div class="panel-header">
        <h3>自定义模型栏目的调用代码</h3>
    </div>
    <div class="panel-body">
        <?php if (empty($columnTags)): ?>
        <div style="text-align:center;padding:30px 0;color:#999;">
            暂无绑定自定义内容模型的栏目。到「栏目管理」新建栏目并绑定自定义模型后，这里会出现该栏目可直接复制的调用代码。
        </div>
        <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:14px;">
            <?php foreach ($columnTags as $col): ?>
            <div class="tag-card">
                <div class="tag-card-head">
                    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                        <strong style="font-size:14px;color:#333;"><?php echo e($col['name']); ?></strong>
                        <span class="badge" style="background:#e6fffb;color:#08979c;"><?php echo e($col['model_title']); ?></span>
                        <span style="font-size:12px;color:#999;">
                            栏目 ID：<?php echo (int)$col['id']; ?>
                            · 模型标识：<?php echo e($col['model']); ?>
                            <?php if (!$col['visible']): ?>· 前台已隐藏<?php endif; ?>
                        </span>
                    </div>
                    <button type="button" class="btn-mini" onclick="copyTag('<?php echo e($col['code_column']); ?>')">复制该栏目代码</button>
                </div>
                <div class="tag-sec-title">
                    只输出本栏目的内容
                    <?php if ((int)$col['content_count'] > 0): ?>
                    （本栏目下已归属 <?php echo (int)$col['content_count']; ?> 条）
                    <?php else: ?>
                    （本栏目下暂无归属内容，先在该模型的内容管理页把内容的「栏目」指向本栏目）
                    <?php endif; ?>
                </div>
                <pre class="tag-example"><code><?php echo e($col['code_column']); ?></code></pre>

                <div class="tag-sec-title" style="margin-top:14px;">输出该模型全部内容（不限栏目）</div>
                <pre class="tag-example"><code><?php echo e($col['code_model']); ?></code></pre>
                <div style="display:flex;justify-content:flex-end;margin-top:6px;">
                    <button type="button" class="btn-mini" onclick="copyTag('<?php echo e($col['code_model']); ?>')">复制这段</button>
                </div>

                <p class="tag-desc" style="margin:10px 0 0;">
                    第一段按栏目 ID 限定（含子栏目），放进任意模板都只输出归属本栏目的内容；第二段不带栏目限制，输出该模型的全部已发布内容。可用字段与全部参数见下方「动态内容」分类。
                </p>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- 标签列表 -->
<div class="panel">
    <div class="panel-header">
        <h3><?php echo $keyword !== '' || $category !== '' ? '搜索结果（' . count($registry) . ' 项）' : '全部标签'; ?></h3>
    </div>
    <div class="panel-body">
        <?php if (empty($registry)): ?>
        <div style="text-align:center;padding:50px 0;color:#999;">没有找到匹配的标签</div>
        <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:16px;">
            <?php foreach ($registry as $tag): ?>
            <?php
            $tagName = $tag['name'] ?? '';
            $cat = $tag['category'] ?? '其他';
            $colors = $catColors[$cat] ?? ['#f0f0f0', '#595959'];
            $isSingle = in_array($tagName, ['sitevar', 'include'], true);
            ?>
            <div class="tag-card">
                <div class="tag-card-head">
                    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                        <code class="tag-name-code">&lt;qbcms:<?php echo e($tagName); ?>&gt;</code>
                        <span class="badge" style="background:<?php echo $colors[0]; ?>;color:<?php echo $colors[1]; ?>;"><?php echo e($cat); ?></span>
                    </div>
                    <button type="button" class="btn-mini" onclick="copyTag('<?php echo e($tag['example'] ?? ''); ?>')">复制示例</button>
                </div>
                <p class="tag-desc"><?php echo e($tag['description'] ?? ''); ?></p>

                <?php if (!empty($tag['params'])): ?>
                <div class="tag-sec-title">参数</div>
                <table class="tag-params-table">
                    <thead>
                        <tr>
                            <th style="width:140px;">参数</th>
                            <th style="width:110px;">默认值</th>
                            <th>说明</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tag['params'] as $param): ?>
                        <tr>
                            <td><code><?php echo e($param['name']); ?></code></td>
                            <td style="color:#999;"><?php echo e($param['default']); ?></td>
                            <td><?php echo e($param['desc']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>

                <?php if (!empty($tag['fields'])): ?>
                <div class="tag-sec-title">可选字段</div>
                <div style="display:flex;flex-wrap:wrap;gap:6px;">
                    <?php if (is_array($tag['fields'])): ?>
                        <?php foreach ($tag['fields'] as $f): ?>
                        <code class="field-chip">[field:<?php echo e($f); ?>]</code>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <span style="font-size:13px;color:#666;"><?php echo e($tag['fields']); ?></span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if (!empty($tag['example'])): ?>
                <div class="tag-sec-title">示例</div>
                <pre class="tag-example"><code><?php echo e($tag['example']); ?></code></pre>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<style>
.page-header { display:flex;justify-content:space-between;align-items:center;margin-bottom:20px; }
.page-header h2 { font-size:20px;color:#333;margin-bottom:4px; }
.page-header .page-desc { font-size:13px;color:#999; }
.page-header-right { display:flex;gap:8px; }

.panel { background:#fff;border:1px solid #e8e8e8;border-radius:6px;margin-bottom:20px;overflow:hidden; }
.panel-header { padding:12px 20px;background:#fafafa;border-bottom:1px solid #e8e8e8; }
.panel-header h3 { font-size:15px;color:#333;margin:0; }
.panel-body { padding:20px; }

.btn { padding:8px 16px;font-size:14px;border-radius:4px;cursor:pointer;text-decoration:none;display:inline-block;border:1px solid transparent; }
.btn-primary { background:#4A6CF7;border-color:#4A6CF7;color:#fff; }
.btn-primary:hover { background:#3B5AEC; }
.btn-default { background:#fff;border-color:#ddd;color:#555; }
.btn-default:hover { border-color:#4A6CF7;color:#4A6CF7; }
.btn-mini { display:inline-block;padding:4px 12px;font-size:12px;border-radius:3px;border:1px solid #ddd;color:#555;background:#fff;text-decoration:none;cursor:pointer; }
.btn-mini:hover { border-color:#4A6CF7;color:#4A6CF7; }

.badge { display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;line-height:1.6; }

.tag-card { border:1px solid #eef0f4;border-radius:6px;padding:16px 18px;background:#fbfcfe; }
.tag-card-head { display:flex;justify-content:space-between;align-items:center;margin-bottom:10px; }
.tag-name-code { font-size:15px;font-weight:600;color:#4A6CF7;background:#eef2ff;padding:2px 10px;border-radius:4px;font-family:Consolas,Monaco,monospace; }
.tag-desc { font-size:13px;color:#666;line-height:1.7;margin:0 0 12px; }
.tag-sec-title { font-size:12px;color:#999;margin:12px 0 6px;font-weight:500; }
.tag-params-table { width:100%;border-collapse:collapse; }
.tag-params-table th { text-align:left;padding:6px 10px;font-size:12px;color:#666;background:#f7f8fa;border-bottom:1px solid #e8e8e8; }
.tag-params-table td { padding:6px 10px;font-size:13px;color:#333;border-bottom:1px solid #f2f3f5; }
.tag-params-table code { background:#f5f5f5;padding:1px 6px;border-radius:3px;font-family:Consolas,Monaco,monospace; }
.field-chip { background:#f6f8ff;border:1px solid #d6e0ff;color:#4A6CF7;padding:2px 8px;border-radius:3px;font-size:12px;font-family:Consolas,Monaco,monospace; }
.tag-example { background:#1e1e2e;color:#cdd6f4;border-radius:4px;padding:12px 14px;font-size:13px;line-height:1.6;margin:0;overflow-x:auto; }
</style>

<script>
function copyTag(text) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function() { alert('示例已复制到剪贴板'); });
    } else {
        var ta = document.createElement('textarea');
        ta.value = text;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        alert('示例已复制到剪贴板');
    }
}
</script>