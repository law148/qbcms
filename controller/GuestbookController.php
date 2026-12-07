<?php
namespace controller;

use qbcms\Core\Controller;
use qbcms\Core\Captcha;

/**
 * 前台留言板控制器
 * URL: /guestbook.html 或 index.php?c=Guestbook&a=index
 */
class GuestbookController extends Controller
{
    public function index() {
        $msg = '';
        $error = '';

        // 处理留言提交
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $result = $this->handlePost();
            if ($result === true) {
                $audit = site_config('guestbook_audit', '0');
                if ($audit === '1' || $audit === 1) {
                    $msg = '<div class="success-box">留言已提交，待管理员审核通过后将显示。</div>';
                } else {
                    $msg = '<div class="success-box">留言提交成功！</div>';
                }
            } else {
                $error = '<div class="error-box">' . $result . '</div>';
            }
        }

        // 加载留言列表
        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;

        $guestbookModel = $this->model('Guestbook');

        // 获取当前会员ID（用于显示其自己的私密留言）
        $memberId = 0;
        if (member_is_logged_in()) {
            $member = member_current();
            $memberId = (int)$member['id'];
        }

        // 分类筛选
        $catId = (int)input('cat_id', 0, 'get');

        // 加载留言类别（供表单和筛选使用）
        $categories = $guestbookModel->getActiveCategories();

        // 导航栏目
        $catModel = $this->model('Category');
        $navCats = $catModel->getChildren(0);

        // 验证码开关
        $captchaEnabled = Captcha::isEnabled('guestbook');

        // 分类级会员开关：启用分类全部为「仅登录会员可留言」且访客未登录时，
        // 留言表单整体替换为登录提示（受理端另有拦截，属双保险）。
        $memberOnlyCatIds = [];
        foreach ($categories as $cat) {
            if (!empty($cat['member_only'])) {
                $memberOnlyCatIds[] = (int)$cat['id'];
            }
        }
        $formBlocked = !member_is_logged_in() && !empty($categories)
            && count($memberOnlyCatIds) === count($categories);

        // 预渲染留言表单 HTML（向后兼容旧模板 {var:form_html}）
        $formHtml = $this->renderForm($captchaEnabled, $categories, $formBlocked);

        // 新增：字段级表单数据（供模板 {qbcms:guestbook_form} 标签拆解布局）
        $formFields = $this->renderFormFields($captchaEnabled, $categories);

        // 留言板页面级设置
        $guestbookSettings = $guestbookModel->getSettings();

        // 留言板页面的封面图与 SEO 统一取自「留言板设置」页（栏目不再承担页面外观，只决定放哪、叫什么）
        $gbSettingImage = trim((string)site_config('guestbook_image', ''));
        $gbHeroImage    = $gbSettingImage;
        $gbName         = trim((string)site_config('guestbook_seo_title', ''));
        if ($gbName === '') { $gbName = '留言板'; }
        $gbDesc         = trim((string)site_config('guestbook_seo_description', ''));
        $gbKeys         = trim((string)site_config('guestbook_seo_keywords', ''));
        $gbSiteName  = (string)site_config('site_name', '本站');
        $gbHero = '';
        if ($gbHeroImage !== '') {
            $gbHero = '<div style="position:relative;max-height:320px;overflow:hidden;">'
                . '<img src="' . e($gbHeroImage) . '" alt="' . e($gbName) . '" style="display:block;width:100%;max-height:320px;object-fit:cover;">'
                . '<div style="position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:0 20px;text-align:center;background:rgba(0,0,0,.35);">'
                . '<h1 style="margin:0 0 8px;font-size:28px;color:#fff;">' . e($gbName) . '</h1>'
                . ($gbDesc !== '' ? '<p style="margin:0;font-size:14px;color:#fff;opacity:.9;">' . e($gbDesc) . '</p>' : '')
                . '</div></div>';
        }
        $gbMeta = '<title>' . e($gbName) . ' - ' . e($gbSiteName) . '</title>'
            . "\n" . '<meta name="keywords" content="' . e($gbKeys) . '">'
            . "\n" . '<meta name="description" content="' . e($gbDesc) . '">';

        $breadcrumb = '<a href="/">首页</a> &raquo; <span>留言板</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '留言板', 'url' => url('Guestbook')],
        ];

        // 预渲染分类筛选 HTML（保留原有变量兼容性）
        $filterHtml = $this->renderFilterForm($categories, $catId);

        $this->display('guestbook', [
            'total'               => 0,
            'pagination'          => '',
            'navCats'             => $navCats,
            'msg'                 => $msg,
            'error'               => $error,
            'form_html'           => $formHtml,                // 向后兼容旧模板
            'form_fields'         => $formFields,              // 供 {qbcms:guestbook_form} 标签拆解
            'captcha_enabled'     => $captchaEnabled,
            'guestbookSettings'   => $guestbookSettings,
            'breadcrumb'          => $breadcrumb,
            'breadcrumb_schema'   => breadcrumb_schema($schemaItems),
            'categories'          => $categories,
            'cat_id'              => $catId,
            'filter_html'         => $filterHtml,
            'guestbook_form_blocked' => $formBlocked,
            // 头图：栏目封面图 > 留言板设置图；都没有时不输出（模板据 guestbook_hero 是否为空渲染区块）
            'image'               => $gbHeroImage,
            'guestbook_hero'      => $gbHero,
            'guestbook_meta'      => $gbMeta,
        ]);
    }

    /**
     * 预渲染分类筛选 HTML
     */
    private function renderFilterForm($categories, $catId) {
        if (empty($categories)) return '';

        $html = '<form method="get" action="/index.php" class="guestbook-filter">';
        $html .= '<input type="hidden" name="c" value="Guestbook">';
        $html .= '<input type="hidden" name="a" value="index">';
        $html .= '<select name="cat_id" onchange="this.form.submit()">';
        $html .= '<option value="0"' . ($catId == 0 ? ' selected' : '') . '>全部分类</option>';
        foreach ($categories as $cat) {
            $html .= '<option value="' . (int)$cat['id'] . '"' . ($catId == (int)$cat['id'] ? ' selected' : '') . '>' . e($cat['name']) . '</option>';
        }
        $html .= '</select>';
        $html .= '</form>';
        return $html;
    }

    /**
     * 预渲染留言列表 HTML（含管理员回复和私密标记）
     */
    private function renderList($list) {
        if (empty($list)) {
            return '<p class="no-guestbook">暂无留言，快来发表第一条留言吧！</p>';
        }
        $html = '<ul class="guestbook-list">';
        foreach ($list as $row) {
            $time = format_time($row['create_time'], 'Y-m-d H:i');
            $isPrivate = !empty($row['is_private']);
            $hasReply = !empty($row['reply']);
            // 会员昵称和头像
            $authorName = !empty($row['member_display_name']) ? $row['member_display_name'] : $row['author'];

            $html .= '<li class="guestbook-item' . ($isPrivate ? ' guestbook-private' : '') . '">';
            if (!empty($row['member_avatar'])) {
                $html .= '<div class="guestbook-avatar"><img src="' . e($row['member_avatar']) . '" alt="' . e($authorName) . '" style="width:100%;height:100%;object-fit:cover;border-radius:50%;"></div>';
            } else {
                $html .= '<div class="guestbook-avatar">' . e(mb_substr($authorName, 0, 1)) . '</div>';
            }
            $categoryName = !empty($row['category_name']) ? $row['category_name'] : '未分类';
            $categoryClass = 'cat-' . (int)($row['category_id'] ?? 0);

            $html .= '<div class="guestbook-body">';
            $html .= '<div class="guestbook-meta">';
            $html .= '<span class="guestbook-author">' . e($authorName) . '</span>';
            if ($isPrivate) {
                $html .= '<span class="guestbook-private-badge">私密</span>';
            }
            $html .= '<span class="guestbook-time">' . e($time) . '</span>';
            $html .= '<span class="guestbook-category-badge ' . e($categoryClass) . '">' . e($categoryName) . '</span>';
            $html .= '</div>';
            $html .= '<div class="guestbook-content">' . e($row['content']) . '</div>';

            // 管理员回复
            if ($hasReply) {
                $replyTime = !empty($row['reply_time']) ? format_time($row['reply_time'], 'Y-m-d H:i') : '';
                if ($replyTime && !empty($row['reply_update_time']) && (int)$row['reply_update_time'] > (int)$row['reply_time']) {
                    $replyTime .= '（最后修改 ' . format_time($row['reply_update_time'], 'Y-m-d H:i') . '）';
                }
                $replyAdmin = !empty($row['reply_admin']) ? $row['reply_admin'] : '管理员';
                $html .= '<div class="guestbook-reply">';
                $html .= '<div class="guestbook-reply-header">' . e($replyAdmin) . '回复' . ($replyTime ? ' <span class="guestbook-reply-time">' . e($replyTime) . '</span>' : '') . '</div>';
                $html .= '<div class="guestbook-reply-body">' . e($row['reply']) . '</div>';
                $html .= '</div>';
            }

            $html .= '</div>';
            $html .= '</li>';
        }
        $html .= '</ul>';
        return $html;
    }

    /**
     * 预渲染留言表单字段（供模板 {qbcms:guestbook_form} 标签拆解布局）
     * @return array 各字段 HTML 片段
     */
    private function renderFormFields($captchaEnabled, $categories = []) {
        $loggedIn = member_is_logged_in();
        $member = $loggedIn ? member_current() : null;

        // 分类选择（仅会员可留言的分类对未登录访客标注，受理端据此拦截）
        $categoryHtml = '';
        if (!empty($categories)) {
            $catLoggedIn = member_is_logged_in();
            $categoryHtml .= '<div class="form-row">';
            $categoryHtml .= '<select name="category_id" class="guestbook-category-select">';
            $categoryHtml .= '<option value="0">选择留言类别（选填）</option>';
            foreach ($categories as $cat) {
                $catLabel = e($cat['name']);
                if (!empty($cat['member_only']) && !$catLoggedIn) {
                    $catLabel .= '（仅会员）';
                }
                $categoryHtml .= '<option value="' . (int)$cat['id'] . '">' . $catLabel . '</option>';
            }
            $categoryHtml .= '</select>';
            $categoryHtml .= '</div>';
        }

        // 昵称（已登录自动填充并只读）
        if ($loggedIn && $member) {
            $authorVal = e($member['display_name'] ?: $member['username']);
            $authorInput = '<input type="text" name="author" value="' . $authorVal . '" placeholder="您的昵称 *" required maxlength="50" class="form-input" readonly>';
        } else {
            $authorInput = '<input type="text" name="author" placeholder="您的昵称 *" required maxlength="50" class="form-input">';
        }

        // 邮箱（已登录自动填充并只读）
        if ($loggedIn && $member) {
            $emailVal = e($member['email'] ?? '');
            $emailInput = '<input type="email" name="email" value="' . $emailVal . '" placeholder="邮箱（选填）" maxlength="100" class="form-input" readonly>';
        } else {
            $emailInput = '<input type="email" name="email" placeholder="邮箱（选填）" maxlength="100" class="form-input">';
        }

        // 电话（始终可填）
        $phoneInput = '<input type="text" name="phone" placeholder="电话（选填）" maxlength="20" class="form-input">';

        // 内容
        $contentInput = '<textarea name="content" placeholder="请输入留言内容... *" required maxlength="1000" rows="4" class="form-textarea"></textarea>';

        // 私密留言（仅登录会员）
        $privateCheckbox = '';
        if ($loggedIn) {
            $privateCheckbox = '<div class="guestbook-private-option">'
                . '<label class="guestbook-private-label">'
                . '<input type="checkbox" name="is_private" value="1">'
                . '<span>私密留言（仅管理员和您自己可见）</span>'
                . '</label>'
                . '</div>';
        }

        // 验证码
        $captchaHtml = '';
        if ($captchaEnabled) {
            $captchaHtml = '<div class="captcha-row">'
                . '<input type="text" name="captcha" placeholder="验证码 *" required maxlength="4" autocomplete="off" class="captcha-input">'
                . '<img src="/captcha.php?name=guestbook&t=' . time() . '" alt="验证码" title="点击刷新" class="captcha-img" onclick="this.src=\'/captcha.php?name=guestbook&t=\'+Date.now()">'
                . '</div>';
        }

        return [
            'action'          => url('Guestbook'),
            'category_html'   => $categoryHtml,
            'author_input'    => $authorInput,
            'email_input'     => $emailInput,
            'phone_input'     => $phoneInput,
            'content_input'   => $contentInput,
            'private_checkbox'=> $privateCheckbox,
            'captcha_html'    => $captchaHtml,
            'submit_button'   => '<button type="submit" class="btn-submit">提交留言</button>',
        ];
    }

    /**
     * 预渲染留言表单 HTML（含类别选择和私密留言选项）
     */
    private function renderForm($captchaEnabled, $categories = [], $blocked = false) {
        // 全部分类仅会员可留言且访客未登录：不渲染表单，给出登录引导
        if ($blocked) {
            return $this->renderFormBlockedTip();
        }

        $html = '<form method="post" action="' . url('Guestbook') . '" class="guestbook-form">';

        // 类别选择下拉框（仅会员可留言的分类对未登录访客标注）
        if (!empty($categories)) {
            $catLoggedIn = member_is_logged_in();
            $html .= '<div class="form-row">';
            $html .= '<select name="category_id" class="guestbook-category-select">';
            $html .= '<option value="0">选择留言类别（选填）</option>';
            foreach ($categories as $cat) {
                $catLabel = e($cat['name']);
                if (!empty($cat['member_only']) && !$catLoggedIn) {
                    $catLabel .= '（仅会员）';
                }
                $html .= '<option value="' . (int)$cat['id'] . '">' . $catLabel . '</option>';
            }
            $html .= '</select>';
            $html .= '</div>';
        }

        // 已登录会员时自动填入用户名和邮箱并设为 readonly
        $loggedIn = member_is_logged_in();
        if ($loggedIn) {
            $member = member_current();
            $authorVal = e($member['display_name'] ?: $member['username']);
            $emailVal  = e($member['email'] ?? '');
            $html .= '<div class="form-row">';
            $html .= '<input type="text" name="author" value="' . $authorVal . '" placeholder="您的昵称 *" required maxlength="50" class="input-third" readonly>';
            $html .= '<input type="email" name="email" value="' . $emailVal . '" placeholder="邮箱（选填）" maxlength="100" class="input-third" readonly>';
            $html .= '<input type="text" name="phone" placeholder="电话（选填）" maxlength="20" class="input-third">';
            $html .= '</div>';
        } else {
            $html .= '<div class="form-row">';
            $html .= '<input type="text" name="author" placeholder="您的昵称 *" required maxlength="50" class="input-third">';
            $html .= '<input type="email" name="email" placeholder="邮箱（选填）" maxlength="100" class="input-third">';
            $html .= '<input type="text" name="phone" placeholder="电话（选填）" maxlength="20" class="input-third">';
            $html .= '</div>';
        }
        $html .= '<textarea name="content" placeholder="请输入留言内容... *" required maxlength="1000" rows="4" class="input-textarea"></textarea>';

        // 私密留言选项（仅限登录会员）
        if ($loggedIn) {
            $html .= '<div class="guestbook-private-option">';
            $html .= '<label class="guestbook-private-label">';
            $html .= '<input type="checkbox" name="is_private" value="1">';
            $html .= '<span>私密留言（仅管理员和您自己可见）</span>';
            $html .= '</label>';
            $html .= '</div>';
        }

        if ($captchaEnabled) {
            $html .= '<div class="captcha-row">';
            $html .= '<input type="text" name="captcha" placeholder="验证码 *" required maxlength="4" autocomplete="off" class="captcha-input">';
            $html .= '<img src="/captcha.php?name=guestbook&t=' . time() . '" alt="验证码" title="点击刷新" class="captcha-img" onclick="this.src=\'/captcha.php?name=guestbook&t=\'+Date.now()">';
            $html .= '</div>';
        }
        $html .= '<button type="submit" class="btn-submit">提交留言</button>';
        $html .= '</form>';
        return $html;
    }

    /**
     * 留言表单的登录引导（启用分类全部仅会员可留言且访客未登录时替代表单）
     * @return string
     */
    private function renderFormBlockedTip() {
        return '<div class="guestbook-login-tip" style="padding:16px;background:#fffbe6;border:1px solid #ffe58f;'
            . 'border-radius:4px;color:#8a6d3b;font-size:14px;">留言板当前仅限登录会员留言，请先 '
            . '<a href="/member/login">登录</a>后发表。</div>';
    }

    /**
     * 处理留言提交
     * @return string|true 错误信息或 true 表示成功
     */
    private function handlePost() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $author      = input('author', '', 'post');
        $email       = input('email', '', 'post');
        $phone       = input('phone', '', 'post');
        $content     = input('content', '', 'post');
        $categoryId  = (int)input('category_id', 0, 'post');
        $isPrivate   = (int)input('is_private', 0, 'post');

        // L3 修复：同 IP 当日留言限次，防止脚本批量刷留言
        if ($this->model('Guestbook')->todayCountByIp(get_client_ip()) >= 10) {
            return '今日留言数已达上限，请明天再试';
        }

        // 检查留言权限（已登录会员）
        if (member_is_logged_in() && !member_has_permission('guestbook')) {
            return '您的账号暂无留言权限，请联系管理员。';
        }

        // 分类级会员开关：仅登录会员可留言的分类，游客一律拒绝
        // 位置固定在落库之前，且不放进会员分支，保证同时覆盖游客与会员
        if ($categoryId > 0) {
            $catRow = $this->model('Guestbook')->findCategory($categoryId);
            if ($catRow && !empty($catRow['member_only']) && !member_is_logged_in()) {
                return '该留言类别仅限登录会员留言，请先登录';
            }
        }

        if (empty($author) || empty($content)) {
            return '昵称和留言内容不能为空';
        }

        // 验证码校验
        if (Captcha::isEnabled('guestbook')) {
            $captchaInput = input('captcha', '', 'post');
            if (!Captcha::verify($captchaInput, 'guestbook')) {
                return '验证码错误或已过期';
            }
        }

        // XSS 防护 + 模板标签防注入
        $author  = mb_substr(strip_tags(strip_template_tags($author)), 0, 50);
        $email   = mb_substr(strip_tags(strip_template_tags($email)), 0, 100);
        $phone   = mb_substr(strip_tags(strip_template_tags($phone)), 0, 20);
        $content = mb_substr(strip_tags(strip_template_tags($content)), 0, 1000);

        // 已登录会员时使用会员信息并关联 member_id
        $memberId = 0;
        $filterUser = null;
        if (member_is_logged_in()) {
            $member = member_current();
            $memberId = (int)$member['id'];
            // 已登录时以会员信息为准，防止篡改
            $author = mb_substr($member['display_name'] ?: $member['username'], 0, 50);
            if (!empty($member['email'])) {
                $email = mb_substr($member['email'], 0, 100);
            }
            $filterUser = ['id' => $memberId, 'name' => $author];
        }

        // 内容安全：敏感词过滤（替换为等长 * 并记录命中日志）
        $author  = filter_sensitive_words($author,  'guestbook', $filterUser);
        $content = filter_sensitive_words($content, 'guestbook', $filterUser);

        $guestbookModel = $this->model('Guestbook');
        $newId = $guestbookModel->add([
            'author'      => $author,
            'email'       => $email,
            'phone'       => $phone,
            'content'     => $content,
            'ip'          => get_client_ip(),
            'member_id'   => $memberId,
            'category_id' => $categoryId,
            'is_private'  => $isPrivate,
        ]);

        // Hook：留言提交成功
        hook('guestbook.after_add', $newId, [
            'author'      => $author,
            'email'       => $email,
            'phone'       => $phone,
            'content'     => $content,
            'ip'          => get_client_ip(),
            'member_id'   => $memberId,
            'category_id' => $categoryId,
            'is_private'  => $isPrivate,
        ]);

        // 新留言通知管理员（后台开启且已配置管理员邮箱时发送）
        $adminEmail = site_config('notify_admin_email', '');
        if (site_config('notify_new_guestbook', '0') === '1' && !empty($adminEmail)) {
            // 多邮箱解析：支持逗号、分号、换行分隔
            $emails = array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $adminEmail)));
            foreach ($emails as $mailTo) {
                if (filter_var($mailTo, FILTER_VALIDATE_EMAIL)) {
                    \qbcms\Core\Mailer::sendTemplate('new_guestbook', $mailTo, [
                        '{author}'     => $author,
                        '{email}'      => $email,
                        '{phone}'      => $phone,
                        '{time}'       => date('Y-m-d H:i:s'),
                        '{content}'    => $content,
                        '{manage_url}' => admin_url('Guestbook'),
                    ]);
                }
            }
        }

        // 新留言短信提醒管理员（开关、管理员手机号均由 Sms 内部判断，未开启时静默跳过）
        \qbcms\Core\Sms::notifyAdmin(
            '新留言：' . mb_substr($author, 0, 12) . ' — ' . mb_substr(preg_replace('/\s+/u', ' ', $content), 0, 40),
            'sms_admin_guestbook'
        );

        return true;
    }

    /**
     * 构建分页 HTML
     */
    private function buildPagination($current, $total, $catId = 0) {
        if ($total <= 1) return '';

        $params = $catId > 0 ? ['cat_id' => $catId] : [];

        $html = '<div class="pagination">';
        if ($current > 1) {
            $html .= '<a href="' . url('Guestbook', 'index', array_merge(['page' => $current - 1], $params)) . '">&laquo; 上一页</a>';
        } else {
            $html .= '<span class="disabled">&laquo; 上一页</span>';
        }

        for ($i = 1; $i <= $total; $i++) {
            if ($i == $current) {
                $html .= '<span class="current">' . $i . '</span>';
            } else {
                $html .= '<a href="' . url('Guestbook', 'index', array_merge(['page' => $i], $params)) . '">' . $i . '</a>';
            }
        }

        if ($current < $total) {
            $html .= '<a href="' . url('Guestbook', 'index', array_merge(['page' => $current + 1], $params)) . '">下一页 &raquo;</a>';
        } else {
            $html .= '<span class="disabled">下一页 &raquo;</span>';
        }
        $html .= '</div>';

        return $html;
    }
}
