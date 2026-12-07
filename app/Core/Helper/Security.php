<?php
/**
 * Security.php
 * 安全相关辅助函数：CSRF防护、会话安全、密码强度、富文本净化
 */

/**
 * 统一会话启动（带安全 Cookie 参数 + CSRF token 初始化）
 *
 * 会话存活策略：
 *  - 应用层"无操作自动登出"由后台设置 admin_session_timeout 控制（0 = 永不超时）。
 *  - 但 PHP 默认 session.gc_maxlifetime=1440（24 分钟），且部分环境多个站点共享
 *    session.save_path，服务端会话回收会早于应用层判定，出现"设为 0 仍自动退出"。
 *  - 这里为本站点指定独立会话目录，并把服务端会话 GC 存活时间与后台设置对齐
 *    （永不超时时取极大值），保证服务端不会早于应用层回收会话。
 */
function ensure_session() {
    static $sessionConfigured = false;
    if (session_status() === PHP_SESSION_ACTIVE) {
        csrf_token();
        return;
    }

    // 读取后台"无操作自动登出"设置（分钟）；读不到时按默认 30 分钟
    $idleMinutes = 30;
    try {
        $idleMinutes = (int) site_config('admin_session_timeout', '30');
    } catch (\Throwable $e) {
        $idleMinutes = 30;
    }
    $neverTimeout = ($idleMinutes <= 0);
    // 永不超时：服务端会话存活时间与 Cookie 有效期取极大值（约 1 年）；
    // 否则至少 24 小时，确保服务端不会早于应用层空闲判定回收/失效。
    $sessionLifetime = $neverTimeout ? 31536000 : max($idleMinutes * 60, 86400);

    if (!$sessionConfigured && session_status() === PHP_SESSION_NONE) {
        // 独立会话目录：避免与其他站点共享 session.save_path 时被其 GC 误删
        $webRoot = defined('APP_PATH') ? dirname(APP_PATH) : dirname(dirname(dirname(__DIR__)));
        $sessionDir = $webRoot . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'sessions';
        if (@is_dir($sessionDir) || @mkdir($sessionDir, 0775, true)) {
            if (@is_writable($sessionDir)) {
                @ini_set('session.save_path', $sessionDir);
                // 匿名会话长期不活动即回收（登录态会话不在此列，见函数注释）
                session_sweep_stale_anonymous($sessionDir);
            }
        }
        @ini_set('session.gc_maxlifetime', (string) $sessionLifetime);
        @ini_set('session.gc_probability', '1');
        @ini_set('session.gc_divisor', '1000');
        $sessionConfigured = true;
    }

    $isHttps = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $cookieLifetime = $neverTimeout ? $sessionLifetime : 0;
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params([
            'lifetime' => $cookieLifetime, 'path' => '/', 'domain' => '',
            'secure' => $isHttps, 'httponly' => true, 'samesite' => 'Lax',
        ]);
    } else {
        session_set_cookie_params($cookieLifetime, '/; SameSite=Lax', '', $isHttps, true);
    }
    if (!@session_start()) {
        return;
    }
    csrf_token();
}

/**
 * 会话目录回收：只清理「长期未活动且不含登录身份」的匿名会话
 *
 * 为什么需要它：后台把「无操作自动登出」设为 0 时，session.gc_maxlifetime 会与之一致
 * 取到一年，PHP 自带的概率式 GC 实际删不掉任何文件；而每个匿名访客都会为 CSRF 生成
 * 一个会话文件，目录只增不减。本函数只回收没有 admin_id / member_id 的旧会话，
 * 登录态会话完全不动，因此不改变「永不超时」的既有语义。
 *
 * 节流：同一目录每天最多扫描一次（.sweep_stamp 记录），不给每次请求增加目录遍历开销。
 *
 * @param string $sessionDir   会话目录（已确认可写）
 * @param int    $retentionDays 匿名会话闲置保留天数
 * @return int 删除的文件数
 */
function session_sweep_stale_anonymous($sessionDir, $retentionDays = 7)
{
    $sessionDir = rtrim((string) $sessionDir, '/\\');
    if ($sessionDir === '' || !is_dir($sessionDir)) {
        return 0;
    }

    // 仅处理 Web 请求：测试与运维脚本（CLI）不触碰线上会话目录
    if (PHP_SAPI === 'cli') {
        return 0;
    }

    $stamp = $sessionDir . DIRECTORY_SEPARATOR . '.sweep_stamp';
    $interval = 86400;
    if (is_file($stamp)) {
        $last = (int) @filemtime($stamp);
        if ($last > 0 && time() - $last < $interval) {
            return 0;
        }
    }
    // 节流标记写不进去就放弃本轮，避免每个请求都遍历目录
    if (!@touch($stamp)) {
        return 0;
    }

    $threshold = time() - max(1, (int) $retentionDays) * 86400;
    $entries = @scandir($sessionDir);
    if (!is_array($entries)) {
        return 0;
    }

    $removed = 0;
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || $entry === '' || $entry[0] === '.') {
            continue;
        }
        $file = $sessionDir . DIRECTORY_SEPARATOR . $entry;
        $mtime = @filemtime($file);
        if ($mtime === false || $mtime > $threshold) {
            continue;
        }
        $size = @filesize($file);
        if ($size === false || $size > 262144) {
            // 异常大的会话文件不猜测内容，保持原样
            continue;
        }
        $data = @file_get_contents($file);
        if ($data === false) {
            continue;
        }
        // 登录态会话（含后台或会员身份）一律保留，服从「永不超时」设置
        if (strpos($data, 'admin_id|') !== false || strpos($data, 'member_id|') !== false) {
            continue;
        }
        if (@unlink($file)) {
            $removed++;
        }
    }
    return $removed;
}

function csrf_token() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        ensure_session();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return bin2hex(random_bytes(32));
        }
    }
    if (!isset($_SESSION)) {
        $_SESSION = [];
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_verify() {
    $token = isset($_POST['_token']) ? (string)$_POST['_token'] : '';
    if ($token === '') {
        $token = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string)$_SERVER['HTTP_X_CSRF_TOKEN'] : '';
    }
    if ($token === '' || session_status() !== PHP_SESSION_ACTIVE) {
        return false;
    }
    return isset($_SESSION['csrf_token']) && hash_equals((string)$_SESSION['csrf_token'], $token);
}

function csrf_guard() {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true)) {
        return;
    }
    if (csrf_verify()) {
        return;
    }
    $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
    if ($isAjax) {
        json_output(['code' => 403, 'success' => false, 'message' => '安全校验失败，请刷新页面后重试'], 403);
        exit;
    }
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>403 安全校验失败</title></head>'
       . '<body style="font-family:Microsoft YaHei,sans-serif;background:#f5f6fa;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;">'
       . '<div style="text-align:center;background:#fff;padding:48px 64px;border-radius:12px;box-shadow:0 4px 20px rgba(0,0,0,.08);">'
       . '<h1 style="font-size:48px;color:#e74c3c;margin:0 0 12px;">403</h1>'
       . '<p style="font-size:16px;color:#555;margin:0 0 8px;">安全校验失败，请刷新页面后重试</p>'
       . '<p style="font-size:13px;color:#999;margin:0;">如需继续操作，请返回上一步并重新提交。</p>'
       . '</div></body></html>';
    exit;
}

function csrf_field() {
    return '<input type="hidden" name="_token" value="' . csrf_token() . '">';
}

function inject_csrf_js($html) {
    $token = csrf_token();
    $js = '<meta name="csrf-token" content="' . $token . '">'
        . '<script>'
        . 'window.QBCMS_CSRF=' . json_encode($token) . ';'
        . 'document.addEventListener("submit",function(e){'
        . 'var f=e.target;if(f&&f.tagName==="FORM"&&f.method&&f.method.toUpperCase()!=="GET"){'
        . 'if(!f.querySelector("input[name=\'_token\']")){'
        . 'var i=document.createElement("input");i.type="hidden";i.name="_token";i.value=window.QBCMS_CSRF;f.appendChild(i);}}},true);'
        . '(function(){var o=XMLHttpRequest.prototype.send;'
        . 'XMLHttpRequest.prototype.send=function(b){'
        . 'if(this._qbm&&this._qbm!=="GET"&&this._qbm!=="HEAD"){this.setRequestHeader("X-CSRF-Token",window.QBCMS_CSRF);}'
        . 'return o.apply(this,arguments);};'
        . 'var op=XMLHttpRequest.prototype.open;'
        . 'XMLHttpRequest.prototype.open=function(m,u){this._qbm=String(m||"").toUpperCase();return op.apply(this,arguments);};})();'
        . 'if(window.fetch){var of=window.fetch;window.fetch=function(u,o){o=o||{};var m=String((o.method||"GET")).toUpperCase();'
        . 'if(m!=="GET"&&m!=="HEAD"){o.headers=o.headers||{};if(o.headers instanceof Headers){o.headers.set("X-CSRF-Token",window.QBCMS_CSRF);}'
        . 'else{o.headers["X-CSRF-Token"]=window.QBCMS_CSRF;}}return of.call(this,u,o);};}'
        . '</script>';
    if (stripos($html, '</body>') !== false) {
        return preg_replace('/<\/body>/i', $js . '</body>', $html, 1);
    }
    return $html . $js;
}

function clean_html($html) {
    if ($html === '') return '';
    // 服务端兜底①：还原编辑器视频占位符（前端 outputRule 未生效时，把
    // <img class="edui-faked-video" _url="..."> 还原为 <video>，避免保存后视频丢失）
    $html = repair_editor_video_placeholders($html);
    // 统一使用 DOM 白名单过滤，替代冗余的正则黑名单
    $html = _clean_html_dom_purify($html);
    // 服务端兜底②：video 的 src 为空但有 <source> 时补全 src；彻底无地址的空播放器清理掉
    $html = repair_empty_video_src($html);
    return $html;
}

/**
 * 模型字段入库净化：editor 走 DOM 白名单，textarea 去标签
 * 用于自定义模型内容的写入与输出，防存储型 XSS（textarea 换行由输出侧 nl2br 保留）。
 */
function sanitize_model_field($type, $value)
{
    $value = is_array($value) ? (string)json_encode($value, JSON_UNESCAPED_UNICODE) : (string)$value;
    if ($type === 'editor') {
        return function_exists('clean_html') ? clean_html($value) : $value;
    }
    if ($type === 'textarea') {
        return strip_tags($value);
    }
    return $value;
}

/**
 * 服务端兜底：把 UEditor 的视频占位 img 还原为 <video>
 * 编辑器内部以 <img class="edui-faked-video" _url="URL"> 占位，
 * 正常情况下由前端 outputRule 在提交前还原为 <video>；若前端还原失败
 * （浏览器缓存/JS 异常等），这里在服务端再次还原，防止视频被丢弃。
 */
function repair_editor_video_placeholders($html) {
    if ($html === '' || stripos($html, '<img') === false) {
        return $html;
    }
    return preg_replace_callback('#<img\b[^>]*>#i', function ($m) {
        $tag = $m[0];
        if (stripos($tag, 'edui-faked-video') === false && stripos($tag, 'edui-upload-video') === false) {
            return $tag;
        }
        $url = _html_attr_value($tag, '_url');
        if ($url === '') { $url = _html_attr_value($tag, '_src'); }
        $url = trim($url);
        if ($url === '') {
            return ''; // 无地址的占位符没有意义，移除
        }
        $w = _html_attr_value($tag, 'width');
        $h = _html_attr_value($tag, 'height');
        $w = ctype_digit($w) ? $w : '600';
        $h = ctype_digit($h) ? $h : '480';
        $u = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $path = parse_url($url, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path ? $path : $url, PATHINFO_EXTENSION));
        if ($ext === 'ogv') { $ext = 'ogg'; }
        if ($ext === '') { $ext = 'mp4'; }
        return '<video class="edui-faked-video video-js" controls preload="none" width="' . $w
            . '" height="' . $h . '" src="' . $u . '" data-setup="{}"><source src="' . $u
            . '" type="video/' . $ext . '"></source></video>';
    }, $html);
}

/**
 * 读取 HTML 标签内某个属性的值（兼容单/双引号，支持无引号裸值）
 */
function _html_attr_value($tag, $name) {
    if (preg_match('/\s' . preg_quote($name, '/') . '\s*=\s*"([^"]*)"/i', $tag, $m)) { return $m[1]; }
    if (preg_match("/\s" . preg_quote($name, '/') . "\s*=\s*'([^']*)'/i", $tag, $m)) { return $m[1]; }
    if (preg_match('/\s' . preg_quote($name, '/') . '\s*=\s*([^\s>]+)/i', $tag, $m)) { return $m[1]; }
    return '';
}

/**
 * 服务端兜底：video 的 src 为空时用内部 <source src> 补全；
 * 若确实无任何地址，则移除该空播放器，避免页面上出现空白占位。
 */
function repair_empty_video_src($html) {
    if ($html === '' || stripos($html, '<video') === false) {
        return $html;
    }
    return preg_replace_callback('#<video\b([^>]*)>(.*?)</video>#is', function ($m) {
        $attr = $m[1];
        $inner = $m[2];
        // 读取原有 src（含单/双引号、裸值、空值）
        $src = trim(_html_attr_value($attr, 'src'));
        if ($src === '') {
            $src = trim(_html_attr_value($inner, 'src')); // 取第一个 <source src>
        }
        // 先剥离开头标签里所有形式的 src（含裸 src / 空 src），避免重复属性
        $attrClean = preg_replace('/\s+src(\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?/i', '', $attr);
        if ($src !== '') {
            $u = htmlspecialchars($src, ENT_QUOTES, 'UTF-8');
            return '<video' . $attrClean . ' src="' . $u . '">' . $inner . '</video>';
        }
        return ''; // 空 src 且无 source，移除
    }, $html);
}

function _clean_html_dom_purify($html) {
    if (trim($html) === '') {
        return '';
    }
    $dom = new DOMDocument('1.0', 'UTF-8');
    @$dom->loadHTML('<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);

    $allowed = [
        'p'=>['class','style','align'],'div'=>['class','style','align'],'span'=>['class','style'],'br'=>[],'hr'=>['class','style'],
        'h1'=>['class','style','align'],'h2'=>['class','style','align'],'h3'=>['class','style','align'],'h4'=>['class','style','align'],'h5'=>['class','style','align'],'h6'=>['class','style','align'],
        'strong'=>['class','style'],'b'=>['class','style'],'em'=>['class','style'],'i'=>['class','style'],'u'=>['class','style'],'s'=>['class','style'],'strike'=>['class','style'],'del'=>['class','style'],'ins'=>['class','style'],'sub'=>['class','style'],'sup'=>['class','style'],
        'a'=>['class','style','href','title','target'],'img'=>['class','style','src','alt','title','width','height'],
        'table'=>['class','style','border','cellpadding','cellspacing','width','align'],'thead'=>['class','style','align','valign'],'tbody'=>['class','style','align','valign'],'tfoot'=>['class','style','align','valign'],'tr'=>['class','style','align','valign'],'td'=>['class','style','align','valign','width','height','colspan','rowspan'],'th'=>['class','style','align','valign','width','height','colspan','rowspan'],'caption'=>['class','style'],'colgroup'=>['class','style','span','width'],'col'=>['class','style','span','width'],
        'ol'=>['class','style','type','start'],'ul'=>['class','style','type'],'li'=>['class','style','value'],
        'blockquote'=>['class','style','cite'],'pre'=>['class','style'],'code'=>['class','style'],'address'=>['class','style'],'figure'=>['class','style'],'figcaption'=>['class','style'],
        'video'=>['class','style','src','width','height','controls','poster','preload','autoplay','loop','muted','data-setup'],'audio'=>['class','style','src','controls','preload','autoplay','loop','muted','data-setup'],'source'=>['src','type','media'],'track'=>['src','kind','srclang','label','default'],
        // L4 修复：移除 iframe/embed/object/param，杜绝嵌入第三方内容与脚本
        'map'=>['name'],'area'=>['shape','coords','href','alt','target'],
        'section'=>['class','style'],'article'=>['class','style'],'aside'=>['class','style'],'header'=>['class','style'],'footer'=>['class','style'],'nav'=>['class','style'],'main'=>['class','style'],'details'=>['class','style','open'],'summary'=>['class','style'],
    ];

    $xpath = new DOMXPath($dom);
    $allNodes = $xpath->query('//*');

    for ($i = $allNodes->length - 1; $i >= 0; $i--) {
        $node = $allNodes->item($i);
        $tagName = strtolower($node->nodeName);

        if ($node->nodeType === XML_TEXT_NODE || in_array($tagName, ['html', 'head', 'body', 'meta', 'doctype'], true)) {
            continue;
        }

        if (!isset($allowed[$tagName])) {
            $text = '';
            foreach ($node->childNodes as $child) {
                $text .= $dom->saveHTML($child);
            }
            $textNode = $dom->createTextNode($text);
            $node->parentNode->replaceChild($textNode, $node);
            continue;
        }

        $safeAttrs = $allowed[$tagName];
        if ($node->hasAttributes()) {
            $attrsToRemove = [];
            foreach ($node->attributes as $attr) {
                $attrName = strtolower($attr->name);
                if (strpos($attrName, 'on') === 0) {
                    $attrsToRemove[] = $attrName;
                    continue;
                }
                if (in_array($attrName, ['href', 'src', 'action', 'data', 'formaction', 'poster', 'background'], true)) {
                    $val = strtolower(trim($attr->value));
                    if (preg_match('/^(javascript|vbscript|data:text\/html|data:image\/svg)/i', $val)) {
                        $attrsToRemove[] = $attrName;
                        continue;
                    }
                }
                if (!in_array($attrName, $safeAttrs, true)) {
                    $attrsToRemove[] = $attrName;
                }
            }
            foreach ($attrsToRemove as $attrName) {
                if ($node instanceof \DOMElement) {
                    $node->removeAttribute($attrName);
                }
            }
        }
    }

    $body = $xpath->query('//body')->item(0);
    if (!$body) {
        return '';
    }
    $result = '';
    foreach ($body->childNodes as $child) {
        $result .= $dom->saveHTML($child);
    }
    return $result;
}

function validate_password_strength($password) {
    if (strlen($password) < 8) {
        return ['valid' => false, 'message' => '密码长度至少 8 位'];
    }
    $types = 0;
    if (preg_match('/[a-z]/', $password)) $types++;
    if (preg_match('/[A-Z]/', $password)) $types++;
    if (preg_match('/\d/', $password)) $types++;
    if (preg_match('/[^a-zA-Z0-9]/', $password)) $types++;
    if ($types < 2) {
        return ['valid' => false, 'message' => '密码需包含至少两类字符（大写字母、小写字母、数字、特殊符号）'];
    }
    return ['valid' => true, 'message' => null];
}

// ===== IP 访问控制 =====

/**
 * 判断单个 IP 是否匹配一条访问规则
 * 支持：精确 IP、通配符（192.168.1.*）、CIDR（192.168.1.0/24）
 * @param string $ip  客户端 IP
 * @param string $rule 单条规则（已 trim）
 * @return bool
 */
function ip_match_rule($ip, $rule) {
    if ($rule === '' || $ip === '') return false;

    // 精确匹配
    if ($ip === $rule) return true;

    // 通配符规则: 192.168.1.*
    if (strpos($rule, '*') !== false) {
        $pattern = '/^' . str_replace('\*', '[0-9]{1,3}', preg_quote($rule, '/')) . '$/';
        return (bool)preg_match($pattern, $ip);
    }

    // CIDR 规则: 192.168.1.0/24
    if (strpos($rule, '/') !== false && strpos($rule, ':') === false) {
        $parts = explode('/', $rule, 2);
        if (count($parts) !== 2 || !is_numeric($parts[1])) return false;
        $netLong = ip2long($parts[0]);
        $ipLong  = ip2long($ip);
        $mask = (int)$parts[1];
        if ($netLong === false || $ipLong === false || $mask < 0 || $mask > 32) return false;
        $maskLong = $mask === 0 ? 0 : (~((1 << (32 - $mask)) - 1) & 0xFFFFFFFF);
        return (($ipLong & $maskLong) === ($netLong & $maskLong));
    }

    return false;
}
/**
 * 判断客户端 IP 是否命中规则列表（每行一条规则）
 * @param string $ip   客户端 IP
 * @param string $list 规则列表（换行分隔）
 * @return bool
 */
function ip_in_list($ip, $list) {
    if (empty($list)) return false;
    $rules = preg_split('/[\r\n]+/', trim($list));
    foreach ($rules as $rule) {
        $rule = trim($rule);
        if ($rule === '' || $rule[0] === '#') continue; // 允许 # 注释行
        if (ip_match_rule($ip, $rule)) return true;
    }
    return false;
}
/**
 * 后台入口 IP 访问控制（黑白名单）
 * 根据站点设置决定是否放行当前请求
 * @return bool true=放行, false=拒绝
 */
function ip_access_gate() {
    $mode = site_config('ip_access_mode', '0');
    if ($mode !== '1' && $mode !== '2') return true; // 0=关闭

    $clientIp = get_client_ip();
    if ($mode === '1') {
        // 白名单模式：不在白名单即拒绝
        return ip_in_list($clientIp, site_config('ip_whitelist', ''));
    }
    // 黑名单模式：命中黑名单即拒绝
    return !ip_in_list($clientIp, site_config('ip_blacklist', ''));
}

// ===== 敏感词过滤 =====

// ==== 敏感词过滤 ====

/**
 * 建表：敏感词命中日志
 */
function ensure_sensitive_word_hits_table() {
    $db = \qbcms\Core\Database::getInstance();
    $table = $db->table('sensitive_word_hits');

    if (defined('DB_TYPE') && DB_TYPE === 'mysql') {
        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `context` VARCHAR(30) NOT NULL DEFAULT '',
            `word` VARCHAR(255) NOT NULL DEFAULT '',
            `original_text` TEXT,
            `ip` VARCHAR(45) NOT NULL DEFAULT '',
            `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `username` VARCHAR(50) NOT NULL DEFAULT '',
            `status` TINYINT NOT NULL DEFAULT 0,
            `create_time` INT UNSIGNED NOT NULL DEFAULT 0,
            INDEX `idx_sw_hits_ctx` (`context`),
            INDEX `idx_sw_hits_word` (`word`),
            INDEX `idx_sw_hits_ctime` (`create_time`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    } else {
        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            context TEXT NOT NULL DEFAULT '',
            word TEXT NOT NULL DEFAULT '',
            original_text TEXT,
            ip TEXT NOT NULL DEFAULT '',
            user_id INTEGER NOT NULL DEFAULT 0,
            username TEXT NOT NULL DEFAULT '',
            status INTEGER NOT NULL DEFAULT 0,
            create_time INTEGER NOT NULL DEFAULT 0
        )";
    }

    $db->exec($sql);
    try {
        if (defined('DB_TYPE') && DB_TYPE === 'mysql') {
            // 索引已在建表语句中声明，此处无需重复
        } else {
            $db->exec("CREATE INDEX IF NOT EXISTS idx_sw_hits_ctx ON {$table} (context)");
            $db->exec("CREATE INDEX IF NOT EXISTS idx_sw_hits_word ON {$table} (word)");
            $db->exec("CREATE INDEX IF NOT EXISTS idx_sw_hits_ctime ON {$table} (create_time)");
        }
    } catch (\Exception $e) { /* 重复建索引可忽略 */ }
}
/**
 * 加载敏感词库（settings 表 `sensitive_words`）
 * @return array [小写词 => 原始词]
 */
function load_sensitive_words() {
    static $words = null;
    if ($words !== null) return $words;

    $raw = site_config('sensitive_words', '');
    if ($raw === '') { $words = []; return $words; }

    $lines = array_filter(array_map('trim', explode("\n", $raw)));
    $result = [];
    foreach ($lines as $line) {
        if ($line === '' || $line[0] === '#') continue;
        $result[mb_strtolower($line, 'UTF-8')] = $line;
    }
    $words = $result;
    return $words;
}
/**
 * 敏感词过滤：命中则替换为等长 * 号，并记录日志
 *
 * @param string $text    原始文本
 * @param string $context 命中场景标识（article/comment/guestbook/contribution/link/admin 等）
 * @param array  $user    当前用户信息 ['id'=>1, 'name'=>'admin']；后台文章保存时传 ['id'=>$_SESSION['admin_id'], 'name'=>$_SESSION['admin_username']]
 * @return string 过滤后的文本
 */
function filter_sensitive_words($text, $context = 'general', $user = null) {
    if (empty($text)) return $text;

    // 开关关闭时直接透传
    $enabled = (int)site_config('sensitive_filter_enabled', '0');
    if ($enabled !== 1) {
        return $text;
    }

    $words = load_sensitive_words();
    if (empty($words)) return $text;

    $hitWords = [];
    $filtered = $text;

    foreach ($words as $lowerWord => $originalWord) {
        // 支持 * 通配符：把 * 转为"非标点非空白"的贪婪匹配，匹配整段直到断句边界
        if (strpos($originalWord, '*') !== false) {
            $pattern = '/' . str_replace('\\*', '[^，。！？、；：\\s]*', preg_quote($originalWord, '/')) . '/iu';
            $filtered = preg_replace_callback($pattern, function ($matches) use ($originalWord, &$hitWords) {
                $hitWords[] = $originalWord;
                return str_repeat('*', mb_strlen($matches[0], 'UTF-8'));
            }, $filtered);
        } else {
            // 纯文本：做不区分大小写的整词/子串替换
            $pattern = '/' . preg_quote($originalWord, '/') . '/iu';
            $filtered = preg_replace_callback($pattern, function ($matches) use ($originalWord, &$hitWords) {
                $hitWords[] = $originalWord;
                return str_repeat('*', mb_strlen($matches[0], 'UTF-8'));
            }, $filtered);
        }
    }

    // 去重并记录命中日志
    if (!empty($hitWords)) {
        $hitWords = array_unique($hitWords);
        record_sensitive_word_hits($context, $hitWords, $text, $user);
    }

    return $filtered;
}
/**
 * 记录敏感词命中日志
 * @param string $context  场景
 * @param array  $hitWords 命中的词列表
 * @param string $text     原始文本（截断前 200 字存入）
 * @param array  $user     ['id'=>int, 'name'=>string]
 */
function record_sensitive_word_hits($context, array $hitWords, $text, $user = null) {
    ensure_sensitive_word_hits_table();
    $db = \qbcms\Core\Database::getInstance();
    $table = $db->table('sensitive_word_hits');

    $userId   = (int)($user['id'] ?? 0);
    $username = ($user['name'] ?? '');
    $ip       = get_client_ip();
    $now      = time();
    $original = mb_substr($text, 0, 200, 'UTF-8');

    foreach ($hitWords as $word) {
        $db->exec(
            "INSERT INTO {$table} (context, word, original_text, ip, user_id, username, status, create_time) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            [$context, $word, $original, $ip, $userId, $username, 0, $now]
        );
    }
}
/**
 * 清理过期敏感词命中日志（默认保留 90 天）
 * @param int $days 保留天数
 */
function prune_sensitive_word_hits($days = 90) {
    $db = \qbcms\Core\Database::getInstance();
    $table = $db->table('sensitive_word_hits');
    $cutoff = time() - ($days * 86400);
    try {
        $db->exec("DELETE FROM {$table} WHERE create_time < ?", [$cutoff]);
    } catch (\Exception $e) { /* SQLite 不返回影响行数，忽略 */ }
}
