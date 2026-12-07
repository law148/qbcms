<?php
namespace controller;

use qbcms\Core\Controller;
use qbcms\Core\Captcha;

/**
 * 前台友情链接控制器
 * URL: /index.php?c=Link&a=apply
 */
class LinkController extends Controller
{
    /**
     * 友情链接列表页（展示已审核通过的链接）
     */
    public function index() {
        $catModel = $this->model('Category');
        $navCats = $catModel->getChildren(0);

        $breadcrumb = '<a href="/">首页</a> &raquo; <span>友情链接</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '友情链接', 'url' => url('Link')],
        ];

        // 未建栏目时的回退路径：封面图、SEO 与模板同样取自「友情链接页设置」
        $linkImage    = trim((string)site_config('link_image', ''));
        $linkDesc     = trim((string)site_config('link_seo_description', ''));
        $linkSeoTitle = trim((string)site_config('link_seo_title', ''));
        $linkKeywords = trim((string)site_config('link_seo_keywords', ''));
        $linkSiteName = (string)site_config('site_name', '本站');
        $linkTplName  = trim((string)site_config('link_template', ''));
        if ($linkTplName === '') { $linkTplName = 'link/list'; }
        $linkHero = '';
        if ($linkImage !== '') {
            $linkHero = '<div style="position:relative;max-height:320px;overflow:hidden;">'
                . '<img src="' . e($linkImage) . '" alt="友情链接" style="display:block;width:100%;max-height:320px;object-fit:cover;">'
                . '<div style="position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:0 20px;text-align:center;background:rgba(0,0,0,.35);">'
                . '<h1 style="margin:0 0 8px;font-size:28px;color:#fff;">友情链接</h1>'
                . ($linkDesc !== '' ? '<p style="margin:0;font-size:14px;color:#fff;opacity:.9;">' . e($linkDesc) . '</p>' : '')
                . '</div></div>';
        }
        $linkMeta = '<title>' . e($linkSeoTitle !== '' ? $linkSeoTitle : '友情链接 - ' . $linkSiteName) . '</title>'
            . "\n" . '<meta name="keywords" content="' . e($linkKeywords) . '">'
            . "\n" . '<meta name="description" content="' . e($linkDesc) . '">';

        $this->display($linkTplName, [
            'navCats'           => $navCats,
            // 模板统一用 {var:category.name} 输出标题：栏目承载时由 ListController 注入真实栏目，
            // 此处回退为内置展示页，给出同名占位，保证同一模板两条路径都有值
            'category'          => ['name' => '友情链接'],
            'breadcrumb'        => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
            'link_hero'         => $linkHero,
            'link_meta'         => $linkMeta,
        ]);
    }

    /**
     * 申请友情链接
     */
    public function apply() {
        $error = '';
        $success = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $result = $this->handlePost();
            if ($result === true) {
                $success = '<div class="success-box">申请提交成功！我们将在审核后展示您的链接。</div>';
            } else {
                $error = '<div class="error-box">' . $result . '</div>';
            }
        }

        // 加载启用的分组
        $groupModel = $this->model('LinkGroup');
        $groups = $groupModel->getAll(true); // status=1 only

        // 验证码开关
        $captchaEnabled = Captcha::isEnabled('link');

        // 预渲染表单 HTML
        $formHtml = $this->renderForm($groups, $captchaEnabled);

        // 导航栏目
        $catModel = $this->model('Category');
        $navCats = $catModel->getChildren(0);

        $breadcrumb = '<a href="/">首页</a> &raquo; <span>友情链接申请</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '友情链接申请', 'url' => url('Link', 'apply')],
        ];

        $this->display('link/apply', [
            'form_html'         => $formHtml,
            'error'             => $error,
            'success'           => $success,
            'navCats'           => $navCats,
            'captcha_enabled'   => $captchaEnabled,
            'breadcrumb'        => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
        ]);
    }

    /**
     * 预渲染申请表单
     */
    private function renderForm($groups, $captchaEnabled) {
        $html = '<form method="post" action="' . url('Link', 'apply') . '" class="link-apply-form">';

        // 分组下拉
        $html .= '<div class="form-group">';
        $html .= '<label>所属分组</label>';
        $html .= '<select name="group_id" class="form-control">';
        $html .= '<option value="0">不选择分组</option>';
        foreach ($groups as $g) {
            $html .= '<option value="' . (int)$g['id'] . '">' . e($g['name']) . '</option>';
        }
        $html .= '</select>';
        $html .= '</div>';

        // 站点名称
        $html .= '<div class="form-group">';
        $html .= '<label>站点名称 <span class="required">*</span></label>';
        $html .= '<input type="text" name="name" required maxlength="100" class="form-control" placeholder="如：我的网站">';
        $html .= '</div>';

        // 站点地址
        $html .= '<div class="form-group">';
        $html .= '<label>站点地址 <span class="required">*</span></label>';
        $html .= '<input type="url" name="url" required maxlength="255" class="form-control" placeholder="https://">';
        $html .= '</div>';

        // Logo 地址
        $html .= '<div class="form-group">';
        $html .= '<label>Logo 地址</label>';
        $html .= '<input type="url" name="logo" maxlength="255" class="form-control" placeholder="https://example.com/logo.png（选填）">';
        $html .= '</div>';

        // 站点描述
        $html .= '<div class="form-group">';
        $html .= '<label>站点描述</label>';
        $html .= '<textarea name="description" rows="3" maxlength="200" class="form-control" placeholder="简要描述您的网站（选填）"></textarea>';
        $html .= '</div>';

        // 联系邮箱
        $html .= '<div class="form-group">';
        $html .= '<label>联系邮箱</label>';
        $html .= '<input type="email" name="email" maxlength="100" class="form-control" placeholder="您的邮箱（选填）">';
        $html .= '</div>';

        // 链接类型
        $html .= '<div class="form-group">';
        $html .= '<label>链接类型</label>';
        $html .= '<div class="radio-group">';
        $html .= '<label><input type="radio" name="type" value="0" checked> 文字链接</label>';
        $html .= '<label><input type="radio" name="type" value="1"> Logo 链接</label>';
        $html .= '</div>';
        $html .= '</div>';

        // 验证码
        if ($captchaEnabled) {
            $html .= '<div class="form-group">';
            $html .= '<label>验证码 <span class="required">*</span></label>';
            $html .= '<div class="captcha-row">';
            $html .= '<input type="text" name="captcha" placeholder="输入验证码" required maxlength="4" autocomplete="off" class="captcha-input">';
            $html .= '<img src="/captcha.php?name=link&t=' . time() . '" alt="验证码" title="点击刷新" class="captcha-img" onclick="this.src=\'/captcha.php?name=link&t=\'+Date.now()">';
            $html .= '</div>';
            $html .= '</div>';
        }

        $html .= '<button type="submit" class="btn-submit">提交申请</button>';
        $html .= '</form>';

        return $html;
    }

    /**
     * 处理申请提交
     * @return string|true 错误信息或 true 表示成功
     */
    private function handlePost() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $name        = input('name', '', 'post');
        $url         = input('url', '', 'post');
        $logo        = input('logo', '', 'post');
        $description = input('description', '', 'post');
        $email       = input('email', '', 'post');
        $groupId     = (int)input('group_id', 0, 'post');
        $type        = (int)input('type', 0, 'post');

        // 基础验证
        if (empty($name) || empty($url)) {
            return '站点名称和地址不能为空';
        }

        // URL 格式验证
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return '站点地址格式不正确，需以 http:// 或 https:// 开头';
        }
        // M5 修复：协议白名单校验
        $scheme = strtolower(parse_url($url, PHP_URL_SCHEME) ?: '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '站点地址协议不合法，仅支持 http:// 或 https://';
        }

        // 验证码校验
        if (Captcha::isEnabled('link')) {
            $captchaInput = input('captcha', '', 'post');
            if (!Captcha::verify($captchaInput, 'link')) {
                return '验证码错误或已过期';
            }
        }

        $ip = get_client_ip();

        // 同一 IP 24 小时限提交 1 次
        $linkModel = $this->model('Link');
        if ($linkModel->checkIpSubmit($ip)) {
            return '您今日已提交过申请，请明天再试';
        }

        // XSS 防护
        $name        = mb_substr(strip_tags($name), 0, 100);
        $url         = mb_substr(strip_tags($url), 0, 255);
        $logo        = mb_substr(strip_tags($logo), 0, 255);
        $description = mb_substr(strip_tags($description), 0, 200);
        $email       = mb_substr(strip_tags($email), 0, 100);

        $linkModel->save([
            'group_id'    => $groupId,
            'name'        => $name,
            'url'         => $url,
            'logo'        => $logo,
            'description' => $description,
            'email'       => $email,
            'type'        => $type,
            'status'      => 0, // 待审核
            'ip'          => $ip,
        ]);

        return true;
    }
}
