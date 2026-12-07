<?php
/**
 * 静态 HTML 管理视图
 *
 * 接收变量：
 * @var string $msg   提示消息
 * @var string $type  提示类型（success / warning / error / info）
 */
$typeClass = 'alert-info';
switch ($type) {
    case 'success': $typeClass = 'alert-success'; break;
    case 'warning': $typeClass = 'alert-warning'; break;
    case 'error':   $typeClass = 'alert-error';   break;
}

// 方案 A：完全动态模式下静态化一律视为关闭（与 html_static_enabled() 同口径）
$rewriteOn     = function_exists('url_rewrite_enabled') ? url_rewrite_enabled() : true;
$staticEnabled = $rewriteOn && site_config('html_static_enable', '0') === '1';
$autoEnabled   = $rewriteOn && site_config('html_static_auto', '0') === '1';
?>

<div class="page-header">
    <h2>静态 HTML 管理</h2>
    <p class="page-desc">一键生成或清理全站静态 HTML 文件（统一输出到 static/html/），减轻服务器压力。</p>
</div>

<?php if (!$rewriteOn): ?>
<div class="alert alert-warning">
    <strong>当前为「完全动态」模式</strong>：伪静态地址已关闭，静态 HTML 不生成也不读取。如需静态化，请先在「站点设置 → 伪静态地址」开启后重新生成。
</div>
<?php endif; ?>

<?php if (!empty($msg)): ?>
<div class="alert <?php echo $typeClass; ?>">
    <?php echo e($msg); ?>
</div>
<?php endif; ?>

<div class="panel">
    <div class="panel-header"><h3>当前状态</h3></div>
    <div class="panel-body">
        <div class="status-grid">
            <div class="status-item">
                <span class="status-label">静态生成</span>
                <span class="status-value <?php echo $staticEnabled ? 'on' : 'off'; ?>">
                    <?php echo $staticEnabled ? '已启用' : '已关闭'; ?>
                </span>
            </div>
            <div class="status-item">
                <span class="status-label">自动更新</span>
                <span class="status-value <?php echo $autoEnabled ? 'on' : 'off'; ?>">
                    <?php echo $autoEnabled ? '已启用' : '已关闭'; ?>
                </span>
            </div>
            <div class="status-item">
                <span class="status-label">开关位置</span>
                <span class="status-value">
                    <a href="<?php echo admin_url('Settings', 'index', ['tab' => 'system']); ?>">前往设置 → 系统功能</a>
                </span>
            </div>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>操作</h3></div>
    <div class="panel-body">
        <div class="action-row">
            <form method="post" action="<?php echo admin_url('StaticHtml', 'generate'); ?>" class="inline-form">
                <button type="submit" class="btn btn-primary" onclick="return confirm('确定要一键生成全部静态页面吗？耗时取决于文章数量。');">
                    一键生成静态页面
                </button>
            </form>
            <form method="post" action="<?php echo admin_url('StaticHtml', 'clear'); ?>" class="inline-form">
                <button type="submit" class="btn btn-danger" onclick="return confirm('确定要删除全部静态文件吗？操作不可恢复。');">
                    清理全部静态文件
                </button>
            </form>
            <form method="post" action="<?php echo admin_url('StaticHtml', 'legacy'); ?>" class="inline-form">
                <button type="submit" class="btn btn-default" onclick="return confirm('确定要清理旧文章目录（static/html/article/）吗？所属栏目无可承载别名的文章产物会被保留。');">
                    清理旧文章目录
                </button>
            </form>
        </div>
        <div class="hint">一键生成：首页 + 所有栏目页 + 所有已发布文章 + 所有单页 + 专题列表/详情 + 留言板 + 自定义模型列表/详情</div>
    </div>
</div>

<?php
// 站点地图状态（控制器未传时自行取一次）
$sm = (isset($sitemap) && is_array($sitemap)) ? $sitemap : \qbcms\Core\Sitemap::info();
?>

<div class="panel">
    <div class="panel-header"><h3>站点地图（/sitemap.xml）</h3></div>
    <div class="panel-body">
        <div class="status-grid">
            <div class="status-item">
                <span class="status-label">站点地址</span>
                <span class="status-value">
                    <?php echo e($sm['base']); ?>
                    <span style="font-size:12px;color:#999;">
                        （<?php echo $sm['source'] === 'setting' ? '取后台「网站地址」设置' : '当前访问域名'; ?>）
                    </span>
                </span>
            </div>
            <div class="status-item">
                <span class="status-label">收录地址数</span>
                <span class="status-value <?php echo $sm['exists'] ? 'on' : 'off'; ?>">
                    <?php if ($sm['exists']): ?>
                        <?php echo (int)$sm['urls']; ?> 条<?php echo $sm['shards'] > 0 ? '（索引 + ' . (int)$sm['shards'] . ' 个分片）' : ''; ?>
                    <?php else: ?>
                        尚未生成
                    <?php endif; ?>
                </span>
            </div>
            <div class="status-item">
                <span class="status-label">最近生成</span>
                <span class="status-value"><?php echo $sm['exists'] ? e($sm['last_built']) : '—'; ?></span>
            </div>
            <div class="status-item">
                <span class="status-label">robots.txt</span>
                <span class="status-value <?php echo $sm['robots'] ? 'on' : 'off'; ?>">
                    <?php echo $sm['robots'] ? '已存在' : '未生成'; ?>
                </span>
            </div>
        </div>

        <?php if (!empty($sm['weak'])): ?>
        <div class="alert alert-warning" style="margin:12px 0 0;">
            当前未能确定对外的正式站点地址：既没有填写「网站地址」，当前访问域名也是本机 / 内网地址。
            按这个地址（<code><?php echo e($sm['base']); ?></code>）写出的站点地图对搜索引擎无效，请到
            <a href="<?php echo admin_url('Settings', 'index', ['tab' => 'system']); ?>">设置 → 网站地址</a>
            填写正式域名后重新生成。
        </div>
        <?php endif; ?>

        <div class="action-row" style="margin-top:16px;">
            <form method="post" action="<?php echo admin_url('StaticHtml', 'sitemap'); ?>" class="inline-form">
                <button type="submit" class="btn btn-primary" onclick="return confirm('确定要重新生成站点地图吗？内容变更后系统已会自动重写。');">
                    生成站点地图
                </button>
            </form>
            <?php if ($sm['exists']): ?>
            <a href="<?php echo e($sm['url']); ?>" target="_blank" class="btn btn-default">打开 /sitemap.xml</a>
            <?php endif; ?>
        </div>
        <div class="hint">
            收录范围：首页、留言板、专题列表、栏目页、文章、单页、自定义模型列表与内容详情（列表只收录第一页）。<br>
            输出为站点根目录下的真实文件 <code>sitemap.xml</code>，抓取时由 Web 服务器直接返回，不需要执行 PHP；地址数超过 5 万条时自动拆分为 <code>sitemap-N.xml</code>，并以 <code>sitemap.xml</code> 作为索引文件。<br>
            生成与本页的「静态化开关」无关；内容增删改后系统会自动重写该文件。<code>robots.txt</code> 仅在缺失时生成，已存在则保留站点自己的文件，不覆盖。
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>目录说明</h3></div>
    <div class="panel-body">
        <ul class="dir-list">
            <li><code>static/html/index.html</code> — 首页</li>
            <li><code>static/html/list/{id}.html</code> — 栏目页（分页 {id}_p{n}.html）</li>
            <li><code>static/html/{栏目别名}/index.html</code> — 栏目别名页（分页 page-{n}.html）</li>
            <li><code>static/html/{栏目别名}/{id}.html</code> — 文章页（与规范地址一致；栏目无可承载别名时回退 <code>article/{id}.html</code>）</li>
            <li><code>static/html/page/{alias}.html</code> — 单页</li>
            <li><code>static/html/topic/index.html</code> — 专题列表</li>
            <li><code>static/html/topic/{alias}.html</code> — 专题详情</li>
            <li><code>static/html/guestbook.html</code> — 留言板</li>
            <li><code>static/html/{模型基址}/index.html</code> — 自定义模型列表（分页 page-{n}.html）</li>
            <li><code>static/html/{模型基址}/{id}.html</code> — 自定义模型详情</li>
        </ul>
        <div class="hint">静态产物统一输出到 static/html/，与 static/ 下的公共资源隔离，便于单独清理与升级保护；需配合 IIS / Apache 伪静态规则使 static/html/ 优先命中。</div>
    </div>
</div>

<style>
.status-grid { display: flex; gap: 40px; flex-wrap: wrap; }
.status-item { display: flex; flex-direction: column; gap: 4px; }
.status-label { font-size: 13px; color: #999; }
.status-value { font-size: 16px; font-weight: 500; color: #333; }
.status-value.on  { color: #52c41a; }
.status-value.off { color: #999; }
.status-value a { color: #4A6CF7; text-decoration: none; }
.status-value a:hover { text-decoration: underline; }
.action-row { display: flex; gap: 16px; align-items: center; flex-wrap: wrap; margin-bottom: 8px; }
.inline-form { display: inline-block; }
.hint { font-size: 12px; color: #999; margin-top: 8px; }
.dir-list { list-style: none; padding: 0; margin: 0; }
.dir-list li { font-size: 13px; color: #555; padding: 4px 0; }
.dir-list code { background: #f5f5f5; padding: 2px 6px; border-radius: 3px; font-size: 12px; }
.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-warning { background: #fffbe6; border: 1px solid #ffe58f; color: #d48806; }
.alert-error   { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }
.alert-info    { background: #e6f7ff; border: 1px solid #91d5ff; color: #1890ff; }
</style>