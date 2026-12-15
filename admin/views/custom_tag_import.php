<?php
/**
 * 自定义标签导入（v1.11.0）
 *
 * 变量：$result 导入结果数组|null，$error 错误提示，$sources 数据源清单
 */
$modeLabels = [
    'skip'      => '跳过同名',
    'overwrite' => '覆盖同名',
    'rename'    => '重命名新建',
];
$actionLabels = [
    'created' => ['新建', '#52c41a'],
    'updated' => ['覆盖', '#4A6CF7'],
    'renamed' => ['改名新建', '#fa8c16'],
    'skipped' => ['跳过', '#999999'],
    'failed'  => ['失败', '#f5222d'],
];
$mode = $result['mode'] ?? 'skip';
?>

<div class="page-header">
    <div class="page-header-left">
        <h2>导入自定义标签</h2>
        <p class="page-desc">上传本系统导出的 <code>.json</code> 文件，或直接粘贴导出内容。数据源型标签与 HTML 自定义内容都可导入，用「冲突策略」决定同名标签如何处理。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('CustomTag', 'index'); ?>" class="btn btn-default">返回列表</a>
        <a href="<?php echo admin_url('CustomTag', 'export'); ?>" class="btn btn-default">导出全部</a>
    </div>
</div>

<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>导入未执行：</strong> <?php echo e($error); ?></div>
<?php endif; ?>

<?php if (!empty($result)): ?>
<?php
$c = $result['counts'];
$okCount = $c['created'] + $c['updated'] + $c['renamed'];
?>
<div class="panel">
    <div class="panel-body" style="padding:16px 20px;">
        <div style="display:flex;gap:18px;flex-wrap:wrap;align-items:center;font-size:14px;">
            <strong>导入完成</strong>
            <span>来源：<?php echo e($result['source']); ?></span>
            <span>策略：<?php echo e($modeLabels[$mode] ?? $mode); ?></span>
            <span>共 <strong><?php echo (int)$result['total']; ?></strong> 条：</span>
            <span style="color:#52c41a;">新建 <?php echo (int)$c['created']; ?></span>
            <span style="color:#4A6CF7;">覆盖 <?php echo (int)$c['updated']; ?></span>
            <span style="color:#fa8c16;">改名新建 <?php echo (int)$c['renamed']; ?></span>
            <span style="color:#999;">跳过 <?php echo (int)$c['skipped']; ?></span>
            <span style="color:#f5222d;">失败 <?php echo (int)$c['failed']; ?></span>
        </div>
        <?php if ($okCount > 0 && !empty($result['static_on'])): ?>
        <div class="alert alert-warning" style="margin:12px 0 0;">
            本站在「HTML 静态页」已开启静态化，导入的 <?php echo (int)$okCount; ?> 处标签已清掉旧静态产物，请到「HTML 静态页」点「重新生成」，前台才会更新。
        </div>
        <?php elseif ($okCount === 0 && (int)$c['skipped'] > 0): ?>
        <div class="alert alert-warning" style="margin:12px 0 0;">
            所有同名标签都被跳过，没有改动任何数据。若要更新内容，请改用「覆盖同名」。
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="panel">
    <div class="table-wrap" style="overflow-x:auto;">
        <table class="table">
            <thead>
                <tr>
                    <th style="width:60px;text-align:center;">#</th>
                    <th style="width:240px;">标签标识</th>
                    <th style="width:100px;text-align:center;">结果</th>
                    <th>说明</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($result['rows'] as $i => $row): ?>
                <?php $meta = $actionLabels[$row['action']] ?? [$row['action'], '#555']; ?>
                <tr>
                    <td style="text-align:center;"><?php echo $i + 1; ?></td>
                    <td><code style="background:#eef2ff;color:#4A6CF7;padding:2px 8px;border-radius:3px;font-size:13px;"><?php echo e($row['name']); ?></code></td>
                    <td style="text-align:center;color:<?php echo $meta[1]; ?>;"><?php echo e($meta[0]); ?></td>
                    <td style="color:#666;font-size:13px;"><?php echo e($row['message']); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<div class="panel">
    <div class="panel-heading"><h3>选择文件或粘贴内容</h3></div>
    <div class="panel-body" style="padding:20px;">
        <form method="post" action="<?php echo admin_url('CustomTag', 'import'); ?>" enctype="multipart/form-data">
            <?php echo csrf_field(); ?>

            <div class="form-group">
                <label class="form-label">① 上传导出文件</label>
                <input type="file" name="file" accept=".json,application/json" style="font-size:14px;">
                <p class="form-tip" style="color:#999;font-size:13px;margin:6px 0 0;">在另一台站点「自定义标签」页点「导出全部」或某条记录的「导出」即可得到该文件；上限 2MB。</p>
            </div>

            <div class="form-group" style="margin-top:18px;">
                <label class="form-label">② 或粘贴 JSON 内容</label>
                <textarea name="payload" rows="8" placeholder='{"schema":"qbcms.custom_tags","schema_version":1,"tags":[...]}'
                          style="width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #ddd;border-radius:4px;font-family:Consolas,Monaco,monospace;font-size:13px;line-height:1.6;"></textarea>
                <p class="form-tip" style="color:#999;font-size:13px;margin:6px 0 0;">上传文件与粘贴内容二者择一，都填时以上传的文件为准。</p>
            </div>

            <div class="form-group" style="margin-top:18px;">
                <label class="form-label">③ 同名标签如何处理</label>
                <div style="display:flex;gap:22px;flex-wrap:wrap;margin-top:4px;">
                    <label style="display:flex;gap:6px;align-items:center;font-size:14px;cursor:pointer;">
                        <input type="radio" name="mode" value="skip" <?php echo $mode === 'skip' ? 'checked' : ''; ?>>
                        跳过同名（只导入新标签）
                    </label>
                    <label style="display:flex;gap:6px;align-items:center;font-size:14px;cursor:pointer;">
                        <input type="radio" name="mode" value="overwrite" <?php echo $mode === 'overwrite' ? 'checked' : ''; ?>>
                        覆盖同名（用导入内容替换）
                    </label>
                    <label style="display:flex;gap:6px;align-items:center;font-size:14px;cursor:pointer;">
                        <input type="radio" name="mode" value="rename" <?php echo $mode === 'rename' ? 'checked' : ''; ?>>
                        重命名新建（自动加 _imported 后缀）
                    </label>
                </div>
            </div>

            <div style="margin-top:22px;display:flex;gap:10px;">
                <button type="submit" class="btn btn-primary">开始导入</button>
                <a href="<?php echo admin_url('CustomTag', 'index'); ?>" class="btn btn-default">取消</a>
            </div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-heading"><h3>导入前须知</h3></div>
    <div class="panel-body" style="padding:18px 20px;font-size:13px;line-height:1.9;color:#555;">
        <ul style="margin:0;padding-left:20px;">
            <li><strong>单条失败不影响其他条目</strong>：每条独立校验与入库，结果表会逐条列出原因（标识非法、数据源未知、写入冲突等）。</li>
            <li><strong>标签标识</strong>只能用字母、数字、下划线（1–64 位），导出文件里的标识不合法时该条会被拒绝。</li>
            <li><strong>跨站迁移请注意条件里的 ID</strong>：数据源型标签的分类 / 专题 / 文章等条件是按源站记录 ID 保存的，导入到另一台站点后需按目标站的实际 ID 在「编辑」页重新选择；HTML 自定义内容不受影响。</li>
            <li><strong>导入即联动缓存</strong>：成功写入的标签会清掉片段缓存与页面输出缓存；若本站开启了「HTML 静态页」，还需到「HTML 静态页」重新生成。</li>
            <li><strong>导入不覆盖站点其他数据</strong>：仅写入自定义标签表，不改文章、栏目、设置。</li>
        </ul>
    </div>
</div>