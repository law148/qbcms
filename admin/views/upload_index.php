<?php
/**
 * 上传文件管理视图（支持列表/图标双视图）
 *
 * @var array  $files       当前目录文件列表
 * @var array  $folders     当前目录文件夹列表
 * @var int    $totalCount  全站文件总数
 * @var string $totalSize   全站总大小
 * @var string $uploadDir   上传目录标识（相对路径 'uploads'，供前端拼接 URL）
 * @var string $currentDir  当前浏览子目录（相对 uploads/）
 * @var array  $breadcrumbs 面包屑路径
 * @var array  $allowedTypes 允许上传类型（分类 => 扩展名数组，来自站点配置）
 * @var array  $admin       当前管理员信息
 */

// 扩展名 => 分类 倒排索引 + 分类图标
$allowedTypes = $allowedTypes ?? [];
$extCategory = [];
foreach ($allowedTypes as $cat => $exts) {
    foreach ($exts as $ext) {
        $extCategory[$ext] = $cat;
    }
}
$typeLabels = [
    'image'   => '图片',
    'video'   => '视频',
    'audio'   => '音频',
    'doc'     => '文档',
    'archive' => '压缩包',
];
$typeIcons = [
    'image'   => '&#128247;',  // 📷
    'video'   => '&#127916;',  // 🎬
    'audio'   => '&#127925;',  // 🎵
    'doc'     => '&#128196;',  // 📄
    'archive' => '&#128230;',  // 📦
];
function upload_file_category($ext, $extCategory) {
    return $extCategory[strtolower($ext)] ?? '';
}
function upload_file_is_image($ext, $extCategory) {
    return upload_file_category($ext, $extCategory) === 'image';
}
function upload_file_icon_html($ext, $extCategory, $typeIcons) {
    $cat = upload_file_category($ext, $extCategory);
    if (isset($typeIcons[$cat])) {
        return $typeIcons[$cat];
    }
    return $typeIcons['doc'];
}
function upload_file_label_html($ext, $extCategory, $typeLabels) {
    $cat = upload_file_category($ext, $extCategory);
    return $typeLabels[$cat] ?? '文件';
}
?>

<div class="page-header">
    <div class="page-header-left">
        <h2><span class="icon">&#128194;</span> 上传文件管理</h2>
        <p class="page-desc">浏览和管理 uploads/ 目录下的上传文件（类型以站点设置-系统功能-上传文件类型勾选为准）。支持列表视图与图标视图切换。</p>
    </div>
</div>

<!-- 概览卡片 -->
<div class="stat-grid" style="margin-bottom:16px;">
    <div class="stat-card">
        <div class="stat-label">文件总数</div>
        <div class="stat-value"><?php echo $totalCount; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">总大小</div>
        <div class="stat-value"><?php echo e($totalSize); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">上传目录</div>
        <div class="stat-value" style="font-size:13px;word-break:break-all;"><?php echo e($uploadDir); ?></div>
    </div>
</div>

<!-- 工具栏：视图切换 + 面包屑 -->
<div class="upload-toolbar" style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;flex-wrap:wrap;gap:10px;">
    <!-- 面包屑 -->
    <div class="breadcrumb" style="display:flex;align-items:center;gap:4px;font-size:13px;color:#64748b;">
        <a href="<?php echo admin_url('Upload', 'index'); ?>" style="color:#4A6CF7;">uploads</a>
        <?php if (!empty($breadcrumbs)): ?>
            <?php foreach ($breadcrumbs as $crumb): ?>
                <span style="color:#94a3b8;">/</span>
                <a href="<?php echo admin_url('Upload', 'index', ['dir' => $crumb['path']]); ?>" style="color:#4A6CF7;"><?php echo e($crumb['name']); ?></a>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <!-- 视图切换 -->
    <div class="view-switcher" style="display:flex;gap:4px;">
        <button type="button" class="view-btn <?php echo input('view', 'list', 'get') === 'list' ? 'active' : ''; ?>" id="view-list" onclick="switchView('list')" title="列表视图">&#9776; 列表</button>
        <button type="button" class="view-btn <?php echo input('view', 'list', 'get') === 'icon' ? 'active' : ''; ?>" id="view-icon" onclick="switchView('icon')" title="图标视图">&#9638; 图标</button>
    </div>
</div>

<!-- 文件列表（列表视图） -->
<div id="view-list-panel" class="view-panel" style="<?php echo input('view', 'list', 'get') !== 'icon' ? '' : 'display:none;'; ?>">
    <div class="panel">
        <div class="panel-header">
            <h3>文件列表</h3>
        </div>
        <div class="panel-body">
            <?php if (empty($files) && empty($folders)): ?>
                <div class="empty-hint" style="text-align:center;padding:48px 0;color:#888;">
                    <p style="font-size:16px;margin:0;">当前目录为空</p>
                    <p style="font-size:13px;margin:8px 0 0;">目录：<?php echo e($uploadDir . ($currentDir ? '/' . $currentDir : '')); ?></p>
                </div>
            <?php else: ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th style="width:60px;text-align:center;">预览</th>
                            <th style="text-align:left;">路径</th>
                            <th style="width:90px;text-align:right;">大小</th>
                            <th style="width:140px;text-align:center;">修改时间</th>
                            <th style="width:80px;text-align:center;">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        <!-- 文件夹行 -->
                        <?php foreach ($folders as $f): ?>
                        <tr>
                            <td style="text-align:center;">
                                <a href="<?php echo admin_url('Upload', 'index', ['dir' => $f['relative']]); ?>" style="text-decoration:none;">
                                    <span style="font-size:28px;color:#f59e0b;">&#128193;</span>
                                </a>
                            </td>
                            <td style="text-align:left;">
                                <a href="<?php echo admin_url('Upload', 'index', ['dir' => $f['relative']]); ?>" style="color:#4A6CF7;text-decoration:none;">
                                    <strong><?php echo e($f['name']); ?></strong>
                                </a>
                                <span style="color:#94a3b8;font-size:12px;">(<?php echo e($f['relative']); ?>)</span>
                            </td>
                            <td style="text-align:right;">-</td>
                            <td style="text-align:center;">-</td>
                            <td style="text-align:center;">
                                <a href="<?php echo admin_url('Upload', 'index', ['dir' => $f['relative']]); ?>" class="btn btn-sm">打开</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <!-- 文件行 -->
                        <?php foreach ($files as $f):
                            $fExt = strtolower($f['extension']);
                            $isImg = upload_file_is_image($fExt, $extCategory);
                            $fLabel = upload_file_label_html($fExt, $extCategory, $typeLabels);
                        ?>
                        <tr>
                            <td style="text-align:center;">
                                <?php if ($isImg): ?>
                                <a href="/uploads/<?php echo e($f['relative']); ?>" target="_blank" title="点击打开图片">
                                    <img src="/uploads/<?php echo e($f['relative']); ?>" alt="" style="width:50px;height:50px;object-fit:cover;border-radius:4px;background:#f1f5f9;display:block;margin:0 auto;"
                                         onerror="this.style.display='none';this.parentNode.innerHTML='<span style=font-size:12px;color:#94a3b8>&#128247;</span>';">
                                </a>
                                <?php else: ?>
                                <span title="<?php echo e($fLabel); ?>" style="font-size:28px;line-height:1;display:block;padding:6px 0;"><?php echo upload_file_icon_html($fExt, $extCategory, $typeIcons); ?></span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:left;">
                                <a href="/uploads/<?php echo e($f['relative']); ?>" target="_blank" style="color:#334155;text-decoration:none;" title="打开文件">
                                    <?php echo e($f['relative']); ?>
                                </a>
                                <span style="color:#94a3b8;font-size:12px;">(<?php echo e($fLabel); ?>)</span>
                            </td>
                            <td style="text-align:right;"><?php echo e($f['size']); ?></td>
                            <td style="text-align:center;"><?php echo e($f['mtime']); ?></td>
                            <td style="text-align:center;">
                                <button type="button" class="btn btn-sm btn-danger" onclick="deleteFile('<?php echo e($f['relative']); ?>')" title="删除">删除</button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- 图标视图 -->
<div id="view-icon-panel" class="view-panel" style="<?php echo input('view', 'list', 'get') === 'icon' ? '' : 'display:none;'; ?>">
    <div class="panel">
        <div class="panel-header">
            <h3>图标视图</h3>
        </div>
        <div class="panel-body">
            <?php if (empty($files) && empty($folders)): ?>
                <div class="empty-hint" style="text-align:center;padding:48px 0;color:#888;">
                    <p style="font-size:16px;margin:0;">当前目录为空</p>
                </div>
            <?php else: ?>
                <div class="icon-grid">
                    <!-- 文件夹 -->
                    <?php foreach ($folders as $f): ?>
                    <div class="icon-item folder-item" onclick="location.href='<?php echo admin_url('Upload', 'index', ['dir' => $f['relative'], 'view' => 'icon']); ?>'">
                        <div class="icon-thumb" style="background:#fef3c7;">
                            <span class="folder-icon">&#128193;</span>
                        </div>
                        <div class="icon-name" title="<?php echo e($f['name']); ?>"><?php echo e($f['name']); ?></div>
                        <div class="icon-meta">文件夹</div>
                    </div>
                    <?php endforeach; ?>
                    <!-- 文件 -->
                    <?php foreach ($files as $f):
                        $fExt = strtolower($f['extension']);
                        $isImg = upload_file_is_image($fExt, $extCategory);
                        $fLabel = upload_file_label_html($fExt, $extCategory, $typeLabels);
                    ?>
                    <div class="icon-item file-item">
                        <?php if ($isImg): ?>
                        <a href="/uploads/<?php echo e($f['relative']); ?>" target="_blank" class="icon-thumb-link" title="点击打开图片">
                            <div class="icon-thumb">
                                <img src="/uploads/<?php echo e($f['relative']); ?>" alt="" loading="lazy"
                                     onerror="this.style.display='none';this.parentNode.innerHTML='<span class=file-placeholder>&#128247;</span>';">
                            </div>
                        </a>
                        <?php else: ?>
                        <div class="icon-thumb icon-thumb-file" title="<?php echo e($fLabel); ?>">
                            <span class="file-placeholder"><?php echo upload_file_icon_html($fExt, $extCategory, $typeIcons); ?></span>
                            <span class="file-type-badge"><?php echo e($fLabel); ?></span>
                        </div>
                        <?php endif; ?>
                        <a href="/uploads/<?php echo e($f['relative']); ?>" target="_blank" class="icon-name" style="text-decoration:none;color:#334155;" title="打开文件">
                            <?php echo e($f['name']); ?>
                        </a>
                        <div class="icon-meta"><?php echo e($f['size']); ?></div>
                        <div class="icon-actions">
                            <button type="button" class="btn btn-xs btn-danger" onclick="event.stopPropagation();deleteFile('<?php echo e($f['relative']); ?>')" title="删除">删除</button>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
// 视图切换
function switchView(view) {
    var url = new URL(window.location.href);
    url.searchParams.set('view', view);
    window.location.href = url.toString();
}

// 删除文件
function deleteFile(file) {
    if (!confirm('确定要删除文件「' + file + '」吗？\n此操作不可恢复！')) return;
    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("Upload", "delete"); ?>', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.setRequestHeader('X-CSRF-Token', '<?php echo csrf_token(); ?>');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            try {
                var res = JSON.parse(xhr.responseText);
                if (res.success) {
                    alert('✓ ' + res.message);
                    location.reload();
                } else {
                    alert('✗ ' + res.message);
                }
            } catch(e) {
                alert('✗ 请求失败，请重试');
            }
        }
    };
    xhr.send('file=' + encodeURIComponent(file) + '&_token=<?php echo csrf_token(); ?>');
}
</script>

<style>
/* ===== 视图切换按钮（独立类名，避免被全局 .btn 覆盖） ===== */
.view-switcher .view-btn {
    background: #ffffff;
    border: 1px solid #cbd5e1;
    color: #475569;
    padding: 6px 14px;
    border-radius: 4px;
    cursor: pointer;
    font-size: 13px;
    font-weight: 500;
    transition: all 0.2s;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    line-height: 1.5;
}
.view-switcher .view-btn:hover {
    background: #f1f5f9;
    border-color: #94a3b8;
    color: #1e293b;
}
.view-switcher .view-btn.active {
    background: #4A6CF7;
    border-color: #4A6CF7;
    color: #ffffff;
    font-weight: 600;
}

/* ===== 图标网格 ===== */
.icon-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
    gap: 16px;
    padding: 8px 0;
}

.icon-item {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: 0 0 10px;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    background: #fff;
    cursor: pointer;
    transition: all 0.2s;
    text-align: center;
    position: relative;
    overflow: hidden;
}
.icon-item:hover {
    border-color: #4A6CF7;
    box-shadow: 0 2px 8px rgba(74,108,247,0.15);
    transform: translateY(-1px);
}

.icon-thumb-link {
    display: block;
    width: 100%;
    text-decoration: none;
}
.icon-thumb {
    width: 100%;
    aspect-ratio: 4 / 3;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    background: #f8fafc;
}
.icon-thumb img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
/* 非图片文件：分类图标 + 类型角标 */
.icon-thumb-file {
    flex-direction: column;
    gap: 4px;
    background: #f1f5f9;
}
.icon-thumb-file .file-placeholder {
    font-size: 36px;
}
.file-type-badge {
    font-size: 10px;
    color: #64748b;
    background: #e2e8f0;
    border-radius: 8px;
    padding: 1px 8px;
    line-height: 1.6;
}
.folder-icon {
    font-size: 48px;
    line-height: 1;
}
.file-placeholder {
    font-size: 36px;
    line-height: 1;
    color: #94a3b8;
}

.icon-name {
    font-size: 12px;
    color: #334155;
    word-break: break-all;
    padding: 8px 8px 2px;
    line-height: 1.4;
    max-width: 100%;
}
.icon-meta {
    font-size: 11px;
    color: #94a3b8;
    padding: 0 8px;
}
.icon-actions {
    display: flex;
    gap: 4px;
    margin-top: 8px;
    padding: 0 8px;
}
.icon-actions .btn-xs {
    padding: 2px 10px;
    font-size: 11px;
}

.folder-item .icon-name {
    font-weight: 600;
    color: #4A6CF7;
}
</style>
