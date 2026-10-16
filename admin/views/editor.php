<?php
/**
 * 编辑器统一加载器
 * 根据 site_config('editor_type') 自动加载对应编辑器资源并初始化
 *
 * 用法（在视图末尾 </form> 之后）：
 *   <?php require __DIR__ . '/editor.php'; ?>
 *   <?php editor_scripts(); ?>
 *   <script>
 *   <?php editor_init('textarea[name="content"]', ['height' => '400px']); ?>
 *   </script>
 *
 * 或简写：
 *   <?php editor_full('content', 'textarea[name="content"]', ['height' => '400px']); ?>
 */

if (!function_exists('editor_scripts')) {
    /**
     * 输出编辑器所需 CSS/JS 标签（根据当前配置）
     */
    function editor_scripts() {
        $type = site_config('editor_type', 'ueditor');
        switch ($type) {
            case 'tinymce':
                echo '<script src="https://cdn.jsdelivr.net/npm/tinymce@7/tinymce.min.js" referrerpolicy="origin"></script>' . "\n";
                echo '<script src="https://cdn.jsdelivr.net/npm/tinymce-i18n@23/langs/zh_CN.js"></script>' . "\n";
                break;

            case 'ueditor':
                $uePath = 'assets/ueditor/';
                echo '<script src="' . $uePath . 'ueditor.config.js"></script>' . "\n";
                echo '<script src="' . $uePath . 'ueditor.all.js"></script>' . "\n";
                echo '<script src="' . $uePath . 'lang/zh-cn/zh-cn.js"></script>' . "\n";
                break;

            case 'kindeditor':
            default:
                $kePath = 'assets/kindeditor/';
                echo '<link rel="stylesheet" href="' . $kePath . 'themes/default/default.css">' . "\n";
                echo '<script src="' . $kePath . 'kindeditor-all-min.js"></script>' . "\n";
                echo '<script src="' . $kePath . 'lang/zh-CN.js"></script>' . "\n";
                // 多图上传 HTML5 覆盖插件（替换内嵌 Flash/SWFUpload 实现）
                echo '<script src="' . $kePath . 'plugins/multiimage/multiimage.html5.js"></script>' . "\n";
                break;
        }
    }
}

if (!function_exists('editor_init')) {
    /**
     * 输出编辑器初始化 JS 代码（纯 JS，不含 <script> 标签）
     *
     * @param string      $selector  CSS 选择器，如 'textarea[name="content"]'
     * @param array       $options   可选：height, upload_url 等
     */
    function editor_init($selector, $options = [], $id = null) {
        $type = site_config('editor_type', 'ueditor');
        $height = (int)($options['height'] ?? 400);
        $uploadUrl = $options['upload_url'] ?? 'assets/kindeditor/php/upload_json.php';

        switch ($type) {
            case 'tinymce':
                echo "tinymce.init({\n";
                echo "    selector: '" . addslashes($selector) . "',\n";
                echo "    height: '" . addslashes($options['height'] ?? '400px') . "',\n";
                echo "    language: 'zh_CN',\n";
                echo "    plugins: 'advlist autolink lists link image charmap preview anchor searchreplace visualblocks code fullscreen insertdatetime media table help wordcount emoticons codesample',\n";
                echo "    toolbar: 'undo redo | formatselect | bold italic backcolor | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | removeformat | image media link unlink | table emoticons codesample | fullscreen preview code help',\n";
                echo "    images_upload_url: '" . addslashes($uploadUrl) . "?format=tinymce',\n";
                echo "    images_upload_handler: function (blobInfo, progress) {\n";
                echo "        return new Promise(function (resolve, reject) {\n";
                echo "            var xhr = new XMLHttpRequest();\n";
                echo "            xhr.open('POST', '" . addslashes($uploadUrl) . "?format=tinymce');\n";
                echo "            xhr.onload = function() {\n";
                echo "                if (xhr.status !== 200) { reject('HTTP ' + xhr.status); return; }\n";
                echo "                var json; try { json = JSON.parse(xhr.responseText); } catch(e) { reject('Invalid JSON'); return; }\n";
                echo "                if (json.error) { reject(json.error); } else { resolve(json.location); }\n";
                echo "            };\n";
                echo "            xhr.onerror = function () { reject('Network Error'); };\n";
                echo "            var formData = new FormData();\n";
                echo "            formData.append('imgFile', blobInfo.blob(), blobInfo.filename());\n";
                echo "            xhr.send(formData);\n";
                echo "        });\n";
                echo "    },\n";
                echo "    convert_urls: false,\n";
                echo "    setup: function (editor) {\n";
                echo "        editor.on('change', function () { editor.save(); });\n";
                echo "    }\n";
                echo "});\n";
                break;

            case 'ueditor':
                // 从选择器提取 id：支持 #id 或 tag#id 格式
                $domId = $id;
                if (empty($domId)) {
                    if (preg_match('/#([a-zA-Z0-9_-]+)/', $selector, $m)) {
                        $domId = $m[1];
                    } else {
                        $domId = 'ueditor_' . substr(md5($selector), 0, 8);
                    }
                }
                $uePath = 'assets/ueditor/';
                $adminDir = defined('ADMIN_DIR') ? ADMIN_DIR : 'admin';
                $serverUrl = '/' . $adminDir . '/assets/ueditor/php/controller.php';
                echo "(function() {\n";
                echo "    window.UE_HOME_URL = '" . addslashes($uePath) . "';\n";
                echo "    var ue = UE.getEditor('" . addslashes($domId) . "', {\n";
                echo "        serverUrl: '" . addslashes($serverUrl) . "',\n";
                echo "        initialFrameWidth: '100%',\n";
                echo "        initialFrameHeight: " . $height . ",\n";
                echo "        zIndex: 90,\n";
                echo "        initialStyle: 'body{font-size:14px} img{max-width:100%;height:auto}',\n";
                echo "        autoHeightEnabled: false,\n";
                echo "        autoSyncData: false,\n";
                echo "        imagePath: '/uploads/',\n";
                echo "        filePath: '/uploads/',\n";
                echo "        scrawlPath: '/uploads/',\n";
                echo "        catcherPath: '/uploads/',\n";
                echo "        videoPath: '/uploads/',\n";
                echo "        wordImagePath: '/uploads/',\n";
                echo "        catcherLocalDomain: ['127.0.0.1','localhost']\n";
                echo "    });\n";
                echo "    ue.addListener('ready', function() { ue.sync(); });\n";
                echo "    ue.addListener('change', function() { ue.sync(); });\n";
                echo "    ue.addListener('blur', function() { ue.sync(); });\n";
                echo "    // 修复：插入视频/图片等操作只触发 contentchange，必须同步，否则保存时丢内容\n";
                echo "    ue.addListener('contentchange', function() { ue.sync(); });\n";
                echo "    ue.addListener('afterinserthtml', function() { ue.sync(); });\n";
                echo "    ue.addListener('ready', function() {\n";
                echo "        try {\n";
                echo "            // 提交时强制同步（双保险）\n";
                echo "            var fm = (ue.textarea && ue.textarea.form) || (ue.container && ue.container.closest && ue.container.closest('form'));\n";
                echo "            if (fm && !fm._ueSyncBound) {\n";
                echo "                fm._ueSyncBound = true;\n";
                echo "                fm.addEventListener('submit', function() { try { ue.sync(); } catch(e) {} });\n";
                echo "            }\n";
                echo "            // 内容变更即时同步（节流 400ms），保证 textarea 始终跟随编辑器内容\n";
                echo "            if (ue.body && window.MutationObserver) {\n";
                echo "                var _t = null;\n";
                echo "                var mo = new MutationObserver(function() {\n";
                echo "                    if (_t) return;\n";
                echo "                    _t = setTimeout(function() { _t = null; try { ue.sync(); } catch(e) {} }, 400);\n";
                echo "                });\n";
                echo "                mo.observe(ue.body, { childList: true, subtree: true, characterData: true, attributes: true });\n";
                echo "            }\n";
                echo "        } catch(e) {}\n";
                echo "    });\n";
                echo "})();\n";
                break;

            case 'kindeditor':
            default:
                $kePath = 'assets/kindeditor/';
                echo "KindEditor.ready(function(K) {\n";
                echo "    K.create('" . addslashes($selector) . "', {\n";
                echo "        width: '100%',\n";
                echo "        height: '" . addslashes($options['height'] ?? '400px') . "',\n";
                echo "        uploadJson: '" . addslashes($kePath) . "php/upload_json.php',\n";
                echo "        fileManagerJson: '" . addslashes($kePath) . "php/file_manager_json.php',\n";
                echo "        allowFileManager: true,\n";
                echo "        filterMode: false,\n";
                echo "        items: [\n";
                echo "            'source', '|', 'undo', 'redo', '|', 'preview', 'print', 'template', 'code', 'cut', 'copy', 'paste',\n";
                echo "            'plainpaste', 'wordpaste', '|', 'justifyleft', 'justifycenter', 'justifyright',\n";
                echo "            'justifyfull', 'insertorderedlist', 'insertunorderedlist', 'indent', 'outdent', 'subscript',\n";
                echo "            'superscript', 'clearhtml', 'quickformat', 'selectall', '|',\n";
                echo "            'formatblock', 'fontname', 'fontsize', '|', 'forecolor', 'hilitecolor', 'bold',\n";
                echo "            'italic', 'underline', 'strikethrough', 'lineheight', 'removeformat', '|',\n";
                echo "            'image', 'multiimage', 'flash', 'media', 'insertfile', 'table', 'hr', 'emoticons',\n";
                echo "            'baidumap', 'pagebreak', 'anchor', 'link', 'unlink', '|', 'fullscreen'\n";
                echo "        ],\n";
                echo "        afterChange: function() { this.sync(); },\n";
                echo "        afterBlur: function() { this.sync(); }\n";
                echo "    });\n";
                echo "});\n";
                break;
        }
    }
}

if (!function_exists('editor_full')) {
    /**
     * 一键输出：先输出 scripts，再输出 <script> 包裹的 init
     *
     * @param string|null $id         DOM id（可复用为选择器）
     * @param string      $selector   CSS 选择器
     * @param array       $options
     */
    function editor_full($id, $selector, $options = []) {
        editor_scripts();
        echo "<script>\n";
        editor_init($selector, $options, $id);
        echo "</script>\n";
    }
}
