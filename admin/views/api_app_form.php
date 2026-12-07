<?php
/**
 * 接口应用新建/编辑表单视图
 *
 * 接收变量：
 * @var array|null $editApp 应用数据（编辑时有值）
 * @var string     $error   错误信息
 * @var int        $success 成功标记（1=创建 2=保存 5=密钥重新生成）
 * @var string     $entry   对外接口入口前缀
 * @var array      $scopes  内置接口范围说明
 * @var array      $admin   当前管理员
 */

$isEdit   = !empty($editApp);
$appId    = $isEdit ? (int)$editApp['id'] : 0;
$nameVal  = $isEdit ? e($editApp['name']) : '';
$scopeVal = $isEdit ? trim((string)$editApp['scope']) : '';
$rateVal  = $isEdit ? (int)$editApp['rate_limit'] : 60;
$remarkVal = $isEdit ? e($editApp['remark']) : '';
$statusVal = $isEdit ? (int)$editApp['status'] : 1;
?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>
<?php if ($success === 1): ?>
<div class="alert alert-success"><strong>✓</strong> 应用已创建，请复制下方 <code>App Key</code> 与 <code>App Secret</code> 交给调用方。</div>
<?php elseif ($success === 2): ?>
<div class="alert alert-success"><strong>✓</strong> 应用已保存。</div>
<?php elseif ($success === 5): ?>
<div class="alert alert-success"><strong>✓</strong> 密钥已重新生成，旧的 App Secret 立即失效，请通知调用方更新。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $isEdit ? '编辑应用' : '添加应用'; ?></h2>
        <p class="page-desc"><?php echo $isEdit ? '修改接口范围、限流额度与启停状态' : '创建一组对外接口调用凭据'; ?></p>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3><?php echo $isEdit ? '应用设置 #' . $appId : '新建应用'; ?></h3>
    </div>
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('ApiApp', 'save'); ?>" class="admin-form">
            <input type="hidden" name="id" value="<?php echo $appId; ?>">

            <div class="form-group">
                <label>应用名称 <span class="required">*</span></label>
                <input type="text" name="name" value="<?php echo $nameVal; ?>"
                       placeholder="如：小程序端 / 数据大屏" required maxlength="50" style="width:320px;">
                <div class="hint">仅用于后台识别，不影响调用。</div>
            </div>

            <div class="form-group">
                <label>接口范围</label>
                <input type="text" name="scope" value="<?php echo e($scopeVal); ?>"
                       placeholder="留空表示全部范围" style="width:320px;">
                <div class="hint">
                    多个范围用逗号分隔，例如 <code>content.read,stats.read</code>；留空或填 <code>*</code> 表示不受限。
                    当前内置范围：
                    <?php foreach ($scopes as $key => $label): ?>
                    <code><?php echo e($key); ?></code><?php echo $label; ?>&nbsp;
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="form-group">
                <label>每分钟限流</label>
                <input type="number" name="rate_limit" value="<?php echo $rateVal; ?>" min="0" max="1000000" style="width:160px;">
                <div class="hint">按「应用 + 调用方 IP」双维度计数，超出后返回 429 与 <code>Retry-After</code>；填 <code>0</code> 表示不限流。</div>
            </div>

            <div class="form-group">
                <label>状态</label>
                <select name="status" style="width:160px;padding:8px 10px;border:1px solid #ddd;border-radius:4px;font-size:14px;">
                    <option value="1" <?php echo $statusVal === 1 ? 'selected' : ''; ?>>启用</option>
                    <option value="0" <?php echo $statusVal === 0 ? 'selected' : ''; ?>>停用</option>
                </select>
                <div class="hint">停用后该凭据的所有请求都会被拒绝（403 app_disabled）。</div>
            </div>

            <div class="form-group">
                <label>备注</label>
                <input type="text" name="remark" value="<?php echo $remarkVal; ?>" maxlength="100" style="width:320px;">
            </div>

            <div class="form-actions">
                <button type="submit" class="btn" style="background:#1a73e8;"><?php echo $isEdit ? '保存修改' : '创建应用'; ?></button>
                <a href="<?php echo admin_url('ApiApp'); ?>" class="btn" style="background:#999;text-decoration:none;">取消</a>
            </div>
        </form>
    </div>
</div>

<?php if ($isEdit): ?>
<div class="panel">
    <div class="panel-header">
        <h3>调用凭据</h3>
    </div>
    <div class="panel-body">
        <div class="form-group">
            <label>App Key</label>
            <div class="cred"><?php echo e($editApp['app_key']); ?></div>
            <div class="hint">请求头 <code>X-App-Key</code> 的值，创建后不再变更。</div>
        </div>
        <div class="form-group">
            <label>App Secret</label>
            <div class="cred"><?php echo e($editApp['app_secret']); ?></div>
            <div class="hint">用于计算 <code>HMAC-SHA256</code> 请求签名（<code>X-Sign</code>），请仅提供给你的调用方。</div>
        </div>
        <div class="form-group">
            <label>接口入口</label>
            <div class="cred"><?php echo e($entry); ?>ping</div>
            <div class="hint">连通性检查动作不需要接口范围，可用于对接前自测。</div>
        </div>
        <form method="post" action="<?php echo admin_url('ApiApp', 'regenerate'); ?>"
              onsubmit="return confirm('重新生成后，旧的 App Secret 立即失效，调用方必须同步更新。确定继续吗？');">
            <input type="hidden" name="id" value="<?php echo $appId; ?>">
            <button type="submit" class="btn" style="background:#fa8c16;">重新生成 App Secret</button>
        </form>
    </div>
</div>
<?php endif; ?>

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

.admin-form .form-group { margin-bottom: 20px; }
.form-group > label { display: block; font-size: 13px; color: #666; font-weight: 500; margin-bottom: 8px; }
.admin-form .form-group input[type=text],
.admin-form .form-group input[type=number] { padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; }
.admin-form .form-group input:focus,
.admin-form .form-group select:focus { border-color: #1a73e8; outline: none; }
.admin-form .required { color: #ff4d4f; }

.cred { font-family: Consolas, Monaco, monospace; font-size: 13px; color: #c7254e; background: #f5f6f8; padding: 8px 12px; border-radius: 4px; word-break: break-all; display: inline-block; min-width: 320px; }

.form-actions { margin-top: 24px; display: flex; gap: 10px; align-items: center; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }

.hint { font-size: 12px; color: #999; line-height: 1.8; margin-top: 6px; }
code { background: #f5f6f8; padding: 1px 5px; border-radius: 3px; font-size: 12px; color: #c7254e; }
</style>