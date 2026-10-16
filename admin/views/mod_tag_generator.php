<?php
/**
 * 标签生成器视图（L2）
 *
 * 交互流程：
 * 1. 下拉选标签 → 右侧显示标签说明（含分类徽章 + 可预览/不可预览标识）
 * 2. 下方显示该标签的参数配置表单（必填项带默认值，非必填留空=不使用）
 * 3. 点击「生成代码」→ 请求后端 → 显示代码块面板
 * 4. 代码块下方：
 *    - 可预览标签：显示「预览效果」按钮，点击后才展开预览面板
 *    - 不可预览标签：显示简要说明（如"此标签依赖模板变量，后台无法预览"）
 *
 * 接收变量：
 * @var string $tagName   默认选中的标签名
 * @var array  $tagNames  全部可生成标签名
 * @var array  $registry  全部标签元数据（key => meta）
 * @var array  $admin     管理员信息
 */
?>

<div class="page-header" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;">
    <div>
        <h2 style="font-size:20px;color:#333;margin-bottom:4px;">标签生成器</h2>
        <p style="font-size:13px;color:#999;">选择标签 → 配置参数 → 生成标准代码 → 预览效果</p>
    </div>
    <div style="display:flex;gap:8px;">
        <a href="<?php echo admin_url('TagGuide'); ?>" class="btn btn-default">📖 标签手册</a>
        <a href="<?php echo admin_url('CustomTag'); ?>" class="btn btn-default">+ 自定义标签</a>
    </div>
</div>

<div class="panel" style="background:#fff;border:1px solid #e8e8e8;border-radius:6px;margin-bottom:20px;">
    <div class="panel-body" style="padding:20px;">
        <!-- 第1步：选择标签 + 标签说明 -->
        <div style="margin-bottom:16px;display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap;">
            <label style="font-size:14px;color:#333;font-weight:500;white-space:nowrap;padding-top:7px;">选择标签</label>
            <select id="tagSelector" style="padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;background:#fff;min-width:180px;">
                <?php foreach ($tagNames as $tn): ?>
                <option value="<?php echo e($tn); ?>" <?php echo $tagName === $tn ? 'selected' : ''; ?>><?php echo e($tn); ?></option>
                <?php endforeach; ?>
            </select>
            <div id="tagDescBox" style="flex:1;min-width:260px;"></div>
        </div>

        <!-- 第2步：参数配置 -->
        <div id="paramsArea" style="margin-bottom:16px;"></div>

        <!-- 第3步：生成代码 -->
        <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
            <button type="button" id="btnGenerate" class="btn btn-primary">生成代码</button>
            <span id="statusText" style="font-size:12px;color:#999;"></span>
        </div>
    </div>
</div>

<!-- 第4步：代码结果 -->
<div id="resultArea" style="display:none;">
    <div class="panel" style="background:#fff;border:1px solid #e8e8e8;border-radius:6px;margin-bottom:20px;">
        <div class="panel-header" style="padding:12px 20px;background:#fafafa;border-bottom:1px solid #e8e8e8;display:flex;justify-content:space-between;align-items:center;">
            <span style="font-size:14px;color:#333;font-weight:500;">生成的模板代码</span>
            <button type="button" onclick="copyGeneratedCode()" class="btn-mini" style="cursor:pointer;">复制代码</button>
        </div>
        <div class="panel-body" style="padding:16px 20px;">
            <pre id="codeBlock" style="background:#1e1e1e;color:#d4d4d4;padding:16px;border-radius:4px;overflow-x:auto;font-size:13px;line-height:1.6;margin:0;"></pre>
        </div>
        <!-- 预览控制区：按钮 或 不可预览说明 -->
        <div id="previewControl" style="padding:12px 20px;background:#fafafa;border-top:1px solid #e8e8e8;text-align:center;"></div>
    </div>
</div>

<!-- 第5步：预览结果面板 -->
<div id="previewArea" style="display:none;">
    <div class="panel" style="background:#fff;border:1px solid #e8e8e8;border-radius:6px;margin-bottom:20px;">
        <div class="panel-header" style="padding:12px 20px;background:#fafafa;border-bottom:1px solid #e8e8e8;">
            <span style="font-size:14px;color:#333;font-weight:500;">预览效果</span>
        </div>
        <div class="panel-body" style="padding:16px 20px;">
            <div id="previewBox" style="border:1px dashed #ddd;border-radius:4px;padding:12px;background:#fafafa;"></div>
            <div id="previewError" class="alert alert-danger" style="margin-top:12px;display:none;"></div>
        </div>
    </div>
</div>

<script>
(function(){
    var registry = <?php echo json_encode($registry, JSON_UNESCAPED_UNICODE); ?>;
    var sel = document.getElementById('tagSelector');
    var descBox = document.getElementById('tagDescBox');
    var paramsArea = document.getElementById('paramsArea');
    var btnGenerate = document.getElementById('btnGenerate');
    var statusText = document.getElementById('statusText');
    var resultArea = document.getElementById('resultArea');
    var codeBlock = document.getElementById('codeBlock');
    var previewControl = document.getElementById('previewControl');
    var previewArea = document.getElementById('previewArea');
    var previewBox = document.getElementById('previewBox');
    var previewError = document.getElementById('previewError');
    var cachedPreviewHtml = '';

    function escapeHtml(str) {
        if (str == null) return '';
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    // 渲染标签描述区（含分类、可预览状态）
    function renderDesc(name) {
        var meta = registry[name] || {};
        var cat = meta.category || '';
        var desc = meta.description || '';
        var previewable = meta.previewable !== false; // 默认 true
        var html = '<div style="padding:8px 12px;background:#fff7e6;border-left:4px solid #faad14;border-radius:4px;font-size:13px;color:#333;line-height:1.5;">';
        if (cat) {
            html += '<span style="display:inline-block;padding:1px 6px;background:#faad14;color:#fff;border-radius:3px;font-size:11px;margin-right:6px;">' + escapeHtml(cat) + '</span>';
        }
        html += '<strong style="color:#d46b08;">' + escapeHtml(name) + '</strong>：' + escapeHtml(desc);
        if (!previewable) {
            html += ' <span style="display:inline-block;padding:1px 6px;background:#f0f0f0;color:#999;border-radius:3px;font-size:11px;margin-left:6px;">不可预览</span>';
        }
        html += '</div>';
        descBox.innerHTML = html;
    }

    // 渲染参数表单
    function renderParams(name) {
        var meta = registry[name] || {};
        var params = meta.params || [];
        if (!params.length) {
            paramsArea.innerHTML = '<div style="font-size:13px;color:#999;">该标签无需参数</div>';
            return;
        }
        var html = '<div style="font-size:12px;color:#999;margin-bottom:10px;">参数配置（不填写 = 不使用；带 <span style="color:#ff4d4f;">*</span> 的必填项已填好默认值）</div>';
        html += '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:14px;">';
        params.forEach(function(p){
            var def = p.default !== undefined ? p.default : '';
            var required = p.required ? '<span style="color:#ff4d4f;">*</span>' : '';
            html += '<div>';
            html += '<label style="display:block;font-size:13px;color:#555;margin-bottom:4px;">' + escapeHtml(p.name) + required + '</label>';
            html += '<input type="text" class="param-input" data-name="' + escapeHtml(p.name) + '"';
            html += ' value="' + escapeHtml(String(def)) + '"';
            html += ' placeholder="不填写 = 不使用"';
            html += ' style="width:100%;padding:6px 10px;border:1px solid #ddd;border-radius:4px;font-size:13px;box-sizing:border-box;">';
            html += '<div style="font-size:11px;color:#999;margin-top:3px;">' + escapeHtml(p.desc || '') + ' &nbsp;默认：' + escapeHtml(String(def !== '' ? def : '空')) + '</div>';
            html += '</div>';
        });
        html += '</div>';
        paramsArea.innerHTML = html;
    }

    // 收集参数（只收集非空值）
    function collectParams() {
        var params = {};
        paramsArea.querySelectorAll('.param-input').forEach(function(input){
            var name = input.getAttribute('data-name');
            var val = input.value.trim();
            if (val !== '') {
                params[name] = val;
            }
        });
        return params;
    }

    // 渲染预览控制区（代码块下方的按钮或说明）
    function renderPreviewControl(name) {
        var meta = registry[name] || {};
        var previewable = meta.previewable !== false;
        if (previewable) {
            previewControl.innerHTML = '<button type="button" id="btnPreview" class="btn btn-primary">预览效果</button>';
            document.getElementById('btnPreview').addEventListener('click', showPreview);
        } else {
            var note = meta.previewNote || '此标签依赖模板上下文，后台预览环境缺少必要数据，建议在前台页面中直接使用查看效果。';
            previewControl.innerHTML = '<span style="font-size:13px;color:#999;">📋 ' + escapeHtml(note) + '</span>';
        }
    }

    // 执行生成代码请求
    function doGenerate() {
        var tag = sel.value;
        var params = collectParams();
        statusText.textContent = '正在生成代码…';
        resultArea.style.display = 'none';
        previewArea.style.display = 'none';
        codeBlock.textContent = '';
        previewBox.innerHTML = '';
        previewError.style.display = 'none';
        previewControl.innerHTML = '';
        cachedPreviewHtml = '';

        var xhr = new XMLHttpRequest();
        xhr.open('POST', '<?php echo admin_url('TagGenerator', 'apiGenerate'); ?>', true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        // CSRF Token 由全局 inject_csrf_js() 自动注入，此处不要手动 setRequestHeader，
        // 否则同名 header 会被浏览器拼接为 "token, token" 导致后端 hash_equals 校验失败返回 403
        xhr.onreadystatechange = function(){
            if (xhr.readyState !== 4) return;
            statusText.textContent = '';
            if (xhr.status === 200) {
                try {
                    var res = JSON.parse(xhr.responseText);
                    codeBlock.textContent = res.code || '';
                    cachedPreviewHtml = res.html || '';
                    resultArea.style.display = 'block';
                    renderPreviewControl(tag);
                    if (res.error) {
                        previewError.textContent = res.error;
                        previewError.style.display = 'block';
                        previewArea.style.display = 'block';
                    }
                } catch (e) {
                    previewError.textContent = '解析响应失败';
                    previewError.style.display = 'block';
                    previewArea.style.display = 'block';
                }
            } else {
                previewError.textContent = '请求失败 (' + xhr.status + ')';
                previewError.style.display = 'block';
                previewArea.style.display = 'block';
            }
        };
        var body = 'tag=' + encodeURIComponent(tag);
        for (var k in params) {
            body += '&params[' + encodeURIComponent(k) + ']=' + encodeURIComponent(params[k]);
        }
        xhr.send(body);
    }

    // 显示预览
    function showPreview() {
        if (!cachedPreviewHtml) {
            previewError.textContent = '暂无预览内容，请先生成代码';
            previewError.style.display = 'block';
            previewArea.style.display = 'block';
            return;
        }
        previewBox.innerHTML = cachedPreviewHtml;
        previewError.style.display = 'none';
        previewArea.style.display = 'block';
        previewArea.scrollIntoView({behavior: 'smooth', block: 'start'});
    }

    // 标签切换事件
    sel.addEventListener('change', function(){
        var name = this.value;
        renderDesc(name);
        renderParams(name);
        resultArea.style.display = 'none';
        previewArea.style.display = 'none';
        codeBlock.textContent = '';
        previewBox.innerHTML = '';
        previewError.style.display = 'none';
        previewControl.innerHTML = '';
        cachedPreviewHtml = '';
        statusText.textContent = '';
    });

    btnGenerate.addEventListener('click', doGenerate);

    // 初始化
    renderDesc(sel.value);
    renderParams(sel.value);
})();

function copyGeneratedCode() {
    var block = document.getElementById('codeBlock');
    if (!block) return;
    var text = block.textContent;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function() { alert('代码已复制到剪贴板'); });
    } else {
        var ta = document.createElement('textarea');
        ta.value = text;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        alert('代码已复制到剪贴板');
    }
}
</script>
