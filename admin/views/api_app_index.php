<?php
/**
 * 接口应用列表视图
 *
 * 接收变量：
 * @var array  $list    应用列表
 * @var string $error   错误信息
 * @var int    $success 成功标记（1=创建 2=保存 3=删除 4=状态更新 5=密钥重新生成）
 * @var string $entry   对外接口入口前缀
 * @var array  $scopes  内置接口范围说明
 * @var array  $admin   当前管理员
 */
?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>
<?php if ($success === 1): ?>
<div class="alert alert-success"><strong>✓</strong> 应用已创建。</div>
<?php elseif ($success === 2 || $success === 5): ?>
<div class="alert alert-success"><strong>✓</strong> 应用已保存。</div>
<?php elseif ($success === 3): ?>
<div class="alert alert-success"><strong>✓</strong> 应用已删除。</div>
<?php elseif ($success === 4): ?>
<div class="alert alert-success"><strong>✓</strong> 应用状态已更新。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>接口应用</h2>
        <p class="page-desc">管理对外接口的调用凭据、接口范围与每分钟限流额度</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('ApiApp', 'form'); ?>" class="btn" style="background:#1a73e8;text-decoration:none;">+ 添加应用</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>应用列表</h3>
    </div>
    <div class="panel-body" style="padding:0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:60px;">ID</th>
                    <th>名称</th>
                    <th style="width:200px;">App Key</th>
                    <th style="width:180px;">接口范围</th>
                    <th style="width:110px;">限流</th>
                    <th style="width:80px;">状态</th>
                    <th style="width:150px;">最近调用</th>
                    <th style="width:180px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="8" style="text-align:center;padding:40px;color:#999;">暂无接口应用，点击右上角「添加应用」创建</td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <?php $enabled = ((int)$row['status'] === 1); ?>
                    <tr>
                        <td style="text-align:center;"><?php echo (int)$row['id']; ?></td>
                        <td>
                            <a href="<?php echo admin_url('ApiApp', 'form', ['id' => $row['id']]); ?>" title="编辑该应用" style="color:#4A6CF7;text-decoration:none;"><?php echo e($row['name']); ?></a>
                            <?php if (!empty($row['remark'])): ?>
                            <div style="font-size:12px;color:#999;margin-top:2px;"><?php echo e($row['remark']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:12px;color:#666;word-break:break-all;"><code><?php echo e($row['app_key']); ?></code></td>
                        <td style="font-size:12px;color:#666;"><?php
                            $scopeText = trim((string)$row['scope']);
                            echo $scopeText === '' ? '<span style="color:#999;">全部</span>' : e($scopeText);
                        ?></td>
                        <td style="font-size:13px;color:#666;">
                            <?php if ((int)$row['rate_limit'] > 0): ?>
                            <?php echo (int)$row['rate_limit']; ?> 次/分
                            <?php else: ?>
                            <span style="color:#999;">不限</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($enabled): ?>
                            <span class="badge badge-on">启用</span>
                            <?php else: ?>
                            <span class="badge badge-off">停用</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:13px;color:#666;">
                            <?php if ((int)$row['last_used_at'] > 0): ?>
                            <?php echo date('Y-m-d H:i', (int)$row['last_used_at']); ?>
                            <?php else: ?>
                            <span style="color:#ccc;">从未调用</span>
                            <?php endif; ?>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('ApiApp', 'form', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <form method="post" action="<?php echo admin_url('ApiApp', 'status'); ?>" style="display:inline;">
                                <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                <input type="hidden" name="status" value="<?php echo $enabled ? 0 : 1; ?>">
                                <button type="submit" class="btn-mini"><?php echo $enabled ? '停用' : '启用'; ?></button>
                            </form>
                            <form method="post" action="<?php echo admin_url('ApiApp', 'delete'); ?>" style="display:inline;"
                                  onsubmit="return confirm('确定删除应用「<?php echo e($row['name']); ?>」吗？删除后其 App Key 立即失效。');">
                                <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                <button type="submit" class="btn-mini btn-danger-mini">删除</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>调用方式</h3>
    </div>
    <div class="panel-body">
        <p class="hint">所有对外接口统一走前台入口，每次请求必须携带 <code>X-App-Key</code>、<code>X-Timestamp</code>、<code>X-Sign</code> 三个请求头。</p>
        <table class="data-table" style="margin-top:12px;">
            <thead>
                <tr>
                    <th style="width:240px;">动作</th>
                    <th style="width:150px;">所需范围</th>
                    <th>说明</th>
                </tr>
            </thead>
            <tbody>
                <tr><td><code><?php echo e($entry); ?>ping</code></td><td>-</td><td>连通性检查，返回服务器时间与本站版本</td></tr>
                <tr><td><code><?php echo e($entry); ?>articles</code></td><td><code>content.read</code></td><td>文章列表，支持 page / page_size / category_id / keyword</td></tr>
                <tr><td><code><?php echo e($entry); ?>article</code></td><td><code>content.read</code></td><td>文章详情，参数 id（含正文）</td></tr>
                <tr><td><code><?php echo e($entry); ?>categories</code></td><td><code>content.read</code></td><td>栏目列表</td></tr>
                <tr><td><code><?php echo e($entry); ?>counts</code></td><td><code>stats.read</code></td><td>站点统计计数</td></tr>
            </tbody>
        </table>

        <div style="margin-top:16px;">
            <h4 style="font-size:13px;color:#333;margin:0 0 8px;">签名算法</h4>
            <ol style="font-size:13px;color:#555;line-height:1.9;margin:0;padding-left:20px;">
                <li>取当前 Unix 秒级时间戳，放入 <code>X-Timestamp</code>（与服务器时间偏差超过 300 秒即被拒绝，用于防重放）</li>
                <li>按下列顺序拼接待签名字符串（各段以换行符分隔）：<br>
                    <code>app_key</code> → <code>timestamp</code> → <code>METHOD</code>（大写）→ <code>PATH</code>（如 /index.php）→ <code>查询串</code>（按键名升序，忽略 c / a / _token）</li>
                <li>以 <code>app_secret</code> 为密钥做 <code>HMAC-SHA256</code>，取小写十六进制结果作为 <code>X-Sign</code></li>
            </ol>
        </div>

        <div style="margin-top:16px;">
            <h4 style="font-size:13px;color:#333;margin:0 0 8px;">内置接口范围</h4>
            <ul style="font-size:13px;color:#555;line-height:1.9;margin:0;padding-left:20px;">
                <?php foreach ($scopes as $key => $label): ?>
                <li><code><?php echo e($key); ?></code> — <?php echo e($label); ?></li>
                <?php endforeach; ?>
                <li><code>*</code> — 全部范围（留空等同于全部范围）</li>
            </ul>
        </div>
    </div>
</div>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error   { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 14px 20px; border-bottom: 1px solid #f0f0f0; background: #fafafa; }
.panel-header h3 { font-size: 15px; color: #333; margin: 0; }
.panel-body { padding: 20px; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; vertical-align: middle; }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-on  { background: #e6fffb; color: #08979c; }
.badge-off { background: #f5f5f5; color: #999; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid #ddd; color: #555; background: #fff; cursor: pointer; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.td-actions { white-space: nowrap; }
.hint { font-size: 13px; color: #888; line-height: 1.8; margin: 0; }
code { background: #f5f6f8; padding: 1px 5px; border-radius: 3px; font-size: 12px; color: #c7254e; }
h4 { font-weight: 500; }
</style>