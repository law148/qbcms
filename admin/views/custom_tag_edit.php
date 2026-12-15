<?php
/**
 * 自定义标签编辑视图（L3）
 *
 * 接收变量：
 * @var array|null $tag     标签数据（新增为 null）；失败回显时为数组
 * @var array      $conds   已配置条件映射 [field => value]
 * @var string     $orderBy 排序字段
 * @var string     $orderDir 排序方向
 * @var array      $sources 数据源白名单
 * @var bool       $isEdit  是否编辑模式
 * @var string     $error   错误信息
 * @var array      $admin   管理员信息
 */

$tag = $tag ?? null;
$conds = $conds ?? [];
$orderBy = $orderBy ?? '';
$orderDir = $orderDir ?? 'desc';
$currentSource = $tag['data_source'] ?? 'article';
?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $isEdit ? '编辑自定义标签' : '新建自定义标签'; ?></h2>
        <p class="page-desc">定义数据源、筛选条件与循环体模板，前台模板中用 {qbcms:custom name="标签名"} 引用。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('CustomTag', 'index'); ?>" class="btn btn-default">返回列表</a>
    </div>
</div>

<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong><?php echo e($error); ?></strong></div>
<?php endif; ?>

<form method="post" action="<?php echo admin_url('CustomTag', 'store'); ?>" id="customTagForm">
    <input type="hidden" name="id" value="<?php echo (int)($tag['id'] ?? 0); ?>">

    <!-- 基础信息 -->
    <div class="panel">
        <div class="panel-header"><h3>基础信息</h3></div>
        <div class="panel-body">
            <div class="form-row">
                <label class="form-label">标签名称 <span style="color:#ff4d4f;">*</span></label>
                <input type="text" name="tag_name" value="<?php echo e($tag['tag_name'] ?? ''); ?>"
                       placeholder="英文字母/数字/下划线，如 hot_articles"
                       style="<?php echo $tag ? 'background:#f5f5f5;' : ''; ?>">
                <div class="form-hint">小写英文字母、数字、下划线，前后台唯一。名称保存后作为引用必须保持一致。</div>
            </div>
            <div class="form-row">
                <label class="form-label">标签说明</label>
                <input type="text" name="tag_desc" value="<?php echo e($tag['tag_desc'] ?? ''); ?>" placeholder="一句话说明该标签的用途">
            </div>
        </div>
    </div>

    <!-- 数据源 -->
    <div class="panel">
        <div class="panel-header"><h3>数据源与条件</h3></div>
        <div class="panel-body">
            <div class="form-row">
                <label class="form-label">数据源 <span style="color:#ff4d4f;">*</span></label>
                <select name="data_source" id="dataSource" style="max-width:280px;">
                    <?php foreach ($sources as $key => $def): ?>
                    <?php if ($key === 'html') { continue; } // 内容片段有独立入口，不在标签表单里出现 ?>
                    <option value="<?php echo e($key); ?>" <?php echo $currentSource === $key ? 'selected' : ''; ?>>
                        <?php echo e($def['label']); ?>（<?php echo e($def['tag']); ?>）
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div id="condArea">
                <?php foreach ($sources as $key => $def): ?>
                <?php $fields = $def['fields']; ?>
                <div class="source-conds" data-source="<?php echo e($key); ?>" <?php echo $currentSource === $key ? '' : 'style="display:none;"'; ?>>
                    <div style="font-size:12px;color:#999;margin-bottom:8px;">筛选条件（留空表示不筛选；仅限下方白名单字段）</div>
                    <?php foreach ($fields as $fieldName): ?>
                    <?php
                    $fieldLabel = $fieldName;
                    $descMap = [
                        'cid' => '栏目ID（0=全部，auto=当前栏目；支持 1,2,3 多栏目）', 'tid' => '专题ID（0=全部，auto=当前专题）',
                        'num' => '输出条数（与下方数量二选一）', 'type' => '文章类型（0=全部）',
                        'pid' => '父栏目ID（0=顶级，auto=当前栏目）', 'gid' => '链接分组ID（0=全部）',
                        'name' => '轮播名称（后台定义的名称）', 'id' => '轮播ID（与名称二选一）',
                        'by' => '排序字段（建议使用下方排序设置）', 'order' => '排序方向（建议使用下方排序设置）',
                    ];
                    // 数据源级 desc 优先，便于同一字段名在不同数据源下给出正确语义（如 name）
                    $fieldLabel = $def['descs'][$fieldName] ?? $descMap[$fieldName] ?? $fieldName;
                    ?>
                    <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;max-width:560px;">
                        <span style="width:60px;font-size:13px;color:#333;flex-shrink:0;"><code><?php echo e($fieldName); ?></code></span>
                        <input type="text" name="conditions[<?php echo e($fieldName); ?>]"
                               value="<?php echo e($conds[$fieldName] ?? ''); ?>"
                               placeholder="<?php echo e($fieldLabel); ?>"
                               style="flex:1;padding:8px 10px;border:1px solid #ddd;border-radius:4px;font-size:13px;">
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
            </div>

            <div style="display:flex;gap:20px;flex-wrap:wrap;margin-top:14px;">
                <div style="flex:1;min-width:200px;">
                    <label class="form-label">排序字段</label>
                    <select name="order_by" class="form-control" style="max-width:240px;">
                        <option value="">默认排序</option>
                        <?php foreach ($sources as $key => $def): ?>
                        <?php foreach ($def['orders'] as $okey => $olabel): ?>
                        <option value="<?php echo e($okey); ?>" data-source="<?php echo e($key); ?>"
                                class="order-opt" <?php echo $currentSource === $key && $orderBy === $okey ? 'selected' : ''; ?>
                                <?php echo $currentSource !== $key ? 'style="display:none;"' : ''; ?>>
                            <?php echo e($olabel); ?>（by=<?php echo e($okey); ?>）
                        </option>
                        <?php endforeach; ?>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label">排序方向</label>
                    <select name="order_dir" class="form-control" style="max-width:140px;">
                        <option value="desc" <?php echo $orderDir === 'desc' ? 'selected' : ''; ?>>倒序 desc</option>
                        <option value="asc" <?php echo $orderDir === 'asc' ? 'selected' : ''; ?>>正序 asc</option>
                    </select>
                </div>
                <div>
                    <label class="form-label">输出数量 <span style="color:#ff4d4f;">*</span></label>
                    <input type="number" name="limit_num" class="form-control" value="<?php echo (int)($tag['limit_num'] ?? 10); ?>" min="1" max="100" style="width:100px;">
                </div>
            </div>
        </div>
    </div>

    <!-- 循环体模板 -->
    <div class="panel">
        <div class="panel-header"><h3>循环体模板</h3></div>
        <div class="panel-body">
            <div class="form-row">
                <label class="form-label">循环体 HTML（每条数据渲染一次）</label>
                <textarea name="tpl_content" rows="7" style="font-family:Consolas,Monaco,monospace;"
                          placeholder="&lt;li&gt;&lt;a href=&quot;[field:url]&quot;&gt;[field:title]&lt;/a&gt; &lt;span&gt;[field:time]&lt;/span&gt;&lt;/li&gt;"
                          ><?php echo e($tag['tpl_content'] ?? ''); ?></textarea>
                <div class="form-hint">
                    使用 [field:xxx] 占位符引用数据字段。文章：url/title/time/datetime/description/thumb_img/hits/author/source；栏目：url/name/alias/description；链接：url/name/logo；专题：url/title/description/image_img；轮播：title/link/image_img。
                    可切换「预览」标签试运行。
                </div>
            </div>
        </div>
    </div>

    <!-- 缓存与状态 -->
    <div class="panel">
        <div class="panel-header"><h3>缓存与状态</h3></div>
        <div class="panel-body">
            <div style="display:flex;gap:20px;flex-wrap:wrap;align-items:flex-end;">
                <div class="form-group-box">
                    <label class="form-label">缓存时间（秒）</label>
                    <input type="number" name="cache_time" class="form-control" value="<?php echo (int)($tag['cache_time'] ?? 0); ?>" min="0" max="86400" style="width:120px;">
                    <div class="form-hint">0 = 不缓存；建议 60~3600。前台命中缓存时不再查询数据库。</div>
                </div>
                <div class="form-group-box">
                    <label class="form-label">状态</label>
                    <select name="status" class="form-control" style="max-width:120px;">
                        <option value="1" <?php echo ((int)($tag['status'] ?? 1)) === 1 ? 'selected' : ''; ?>>启用</option>
                        <option value="0" <?php echo ((int)($tag['status'] ?? 1)) === 0 ? 'selected' : ''; ?>>停用</option>
                    </select>
                </div>
                <div style="flex:1;"></div>
                <div style="display:flex;gap:8px;">
                    <button type="button" class="btn btn-default" id="btnPreview">预览</button>
                    <button type="submit" class="btn btn-primary">保存</button>
                </div>
            </div>
        </div>
    </div>
</form>

<!-- 预览结果面板 -->
<div class="panel" id="previewPanel" style="display:none;">
    <div class="panel-header"><h3>预览结果</h3></div>
    <div class="panel-body" id="previewBody" style="border:1px dashed #d9e2f3;border-radius:4px;background:#fbfcfe;line-height:1.8;"></div>
</div>

<style>
.page-header { display:flex;justify-content:space-between;align-items:center;margin-bottom:20px; }
.page-header h2 { font-size:20px;color:#333;margin-bottom:4px; }
.page-header .page-desc { font-size:13px;color:#999; }
.page-header-right { display:flex;gap:8px; }

.alert { padding:12px 16px;border-radius:4px;margin-bottom:20px;font-size:14px; }
.alert-error { background:#fff2f0;border:1px solid #ffccc7;color:#cf1322; }

.panel { background:#fff;border:1px solid #e8e8e8;border-radius:6px;margin-bottom:20px;overflow:hidden; }
.panel-header { padding:12px 20px;background:#fafafa;border-bottom:1px solid #e8e8e8; }
.panel-header h3 { font-size:15px;color:#333;margin:0; }
.panel-body { padding:20px; }

.form-row { margin-bottom:16px; }
.form-label { display:block;margin-bottom:6px;font-size:13px;color:#555;font-weight:500; }
.form-row input[type="text"], .form-row input[type="number"], .form-row select,
.form-row textarea {
    width:100%;padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;background:#fff;
}
.form-row textarea { line-height:1.7; }
.form-hint { font-size:12px;color:#999;margin-top:4px;line-height:1.6; }

/* 统一表单控件样式 */
.form-control {
    padding:6px 10px;
    border:1px solid #d9d9d9;
    border-radius:4px;
    font-size:14px;
    background:#fff;
    color:#333;
}
.form-control:focus {
    outline:none;
    border-color:#4A6CF7;
    box-shadow:0 0 0 2px rgba(74,108,247,0.15);
}
.form-group-box {
    border:1px solid #e8e8e8;
    border-radius:6px;
    padding:14px 16px;
    background:#fafbfc;
}
.form-group-box .form-label { margin-top:0; }
.form-group-box .form-control { background:#fff; }

.btn { padding:8px 16px;font-size:14px;border-radius:4px;cursor:pointer;text-decoration:none;display:inline-block;border:1px solid transparent; }
.btn-primary { background:#4A6CF7;border-color:#4A6CF7;color:#fff; }
.btn-primary:hover { background:#3B5AEC; }
.btn-default { background:#fff;border-color:#ddd;color:#555; }
.btn-default:hover { border-color:#4A6CF7;color:#4A6CF7; }
</style>

<script>
(function() {
    var dataSource = document.getElementById('dataSource');
    var condAreas = document.querySelectorAll('.source-conds');
    var orderOpts = document.querySelectorAll('.order-opt');
    var orderSelect = document.querySelector('select[name="order_by"]');

    // 切换数据源时联动条件区与排序项显隐
    dataSource.addEventListener('change', function() {
        var ds = dataSource.value;
        condAreas.forEach(function(area) {
            area.style.display = area.getAttribute('data-source') === ds ? '' : 'none';
        });
        orderOpts.forEach(function(opt) {
            opt.style.display = opt.getAttribute('data-source') === ds ? '' : 'none';
        });
        // 若当前选中排序项不属于新数据源则重置
        var sel = orderSelect.options[orderSelect.selectedIndex];
        if (sel && sel.getAttribute('data-source') !== ds) {
            orderSelect.value = '';
        }
    });

    // 预览：构造完整标签代码走 TagGenerator.preview
    var btnPreview = document.getElementById('btnPreview');
    var previewPanel = document.getElementById('previewPanel');
    var previewBody = document.getElementById('previewBody');

    btnPreview.addEventListener('click', function() {
        previewPanel.style.display = 'none';
        previewBody.innerHTML = '预览中…';

        var form = document.getElementById('customTagForm');
        var fd = new FormData(form);
        var ds = dataSource.value;
        // 组装预览代码：条件字段映射为内置标签属性
        // 注意：content（自定义内容）数据源的 name 是模型标识（如 product、job），
        // 不能被临时的 preview_tmp_* 标签名占用，否则会生成重复 name 属性。
        var tagMap = {
            article: 'arclist',
            category: 'catlist',
            link: 'linklist',
            slider: 'slider',
            topic: 'topiclist',
            content: 'contentlist'
        };
        var tagName = tagMap[ds] || 'arclist';
        var condMap = {
            article: ['cid', 'tid', 'num', 'type', 'by', 'order'],
            category: ['pid', 'num'],
            link: ['gid', 'num'],
            slider: ['name', 'id'],
            topic: ['num', 'by', 'order'],
            content: ['name', 'num']
        };
        var attrs = (ds === 'content') ? '' : ('name="preview_tmp_' + Date.now() + '"');
        (condMap[ds] || []).forEach(function(f) {
            var v = (fd.get('conditions[' + f + ']') || '').trim();
            if (v !== '') attrs += (attrs === '' ? '' : ' ') + f + '="' + v + '"';
        });
        var by = (fd.get('order_by') || '').trim();
        var dir = (fd.get('order_dir') || 'desc').trim();
        if (by !== '') { attrs += (attrs === '' ? '' : ' ') + 'by="' + by + '" order="' + dir + '"'; }
        if (fd.get('limit_num')) { attrs += (attrs === '' ? '' : ' ') + 'num="' + (fd.get('limit_num') || 10) + '"'; }

        var tpl = (fd.get('tpl_content') || '').trim() ||
                  '    <li><a href="[field:url]">[field:title]</a> <span>[field:time]</span></li>\n';
        var code = '{qbcms:' + tagName + (attrs === '' ? '' : ' ' + attrs) + '}\n' + tpl + '{/qbcms:' + tagName + '}';

        // 用生成器预览 API
        fetch('<?php echo admin_url('TagGenerator', 'apiPreview'); ?>', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'c=TagGenerator&a=apiPreview&code=' + encodeURIComponent(code)
        }).then(function(res) { return res.json(); }).then(function(data) {
            previewBody.innerHTML = data.html || (data.error || '该标签暂无匹配数据');
            previewPanel.style.display = 'block';
        }).catch(function() {
            previewBody.innerHTML = '预览请求失败';
            previewPanel.style.display = 'block';
        });
    });
})();
</script>