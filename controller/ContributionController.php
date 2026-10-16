<?php
namespace controller;

use qbcms\Core\Controller;
use qbcms\Core\Captcha;

/**
 * 前台投稿控制器
 * 会员投稿功能：创建、编辑、删除自己的投稿
 *
 * URL: /contribution/list|/contribution/create|/contribution/edit|/contribution/delete
 */
class ContributionController extends Controller
{
    /**
     * 投稿列表（会员自己的投稿）
     */
    public function list() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode($this->currentUrl())]));
        }

        $member = member_current();
        $memberModel = $this->model('Member');
        $memberData = $memberModel->findById($member['id']);
        $page = max(1, (int)input('page', 1, 'get'));
        $pageSize = 15;

        $result = $memberModel->getMemberArticles($member['id'], $page, $pageSize);

        // Pre-render list HTML with edit/delete links
        $listHtml = $this->renderList($result['list']);

        $this->display('member/contribution/list', [
            'member'         => $memberData,
            'list_html'      => $listHtml,
            'total'          => $result['total'],
            'page'           => $result['page'],
            'totalPages'     => $result['totalPages'],
            'create_url'     => $this->url('create'),
            'dashboard_url'  => member_url('dashboard'),
            'pagination'     => $this->renderPagination($result['page'], $result['totalPages']),
            'member_sidebar' => member_sidebar('contributions', $memberData),
        ]);
    }

    /**
     * 创建投稿
     */
    public function create() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode($this->currentUrl())]));
        }

        $member = member_current();
        $memberModel = $this->model('Member');
        $memberData = $memberModel->findById($member['id']);
        $catModel = $this->model('Category');

        // Get member's allowed category IDs
        $allowedIds = $memberModel->getCategories($member['id']);

        // If no categories assigned, show message
        if (empty($allowedIds)) {
            $this->display('member/contribution/message', [
                'title'   => '暂无投稿权限',
                'message' => '您尚未被分配可投稿的栏目，请联系管理员开通权限。',
                'back_url'=> member_url('dashboard'),
                'back_text' => '返回会员中心',
                'confirm_link' => '',
                'member_sidebar' => member_sidebar('create', $memberData),
            ]);
            return;
        }

        // Get category tree and filter to allowed ones
        $tree = $catModel->getTree();
        $categoryOptions = $this->renderCategoryOptions($tree, $allowedIds);

        $error = '';
        $success = '';

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                // 检查投稿权限
                if (!member_has_permission('contribution')) {
                    $error = '您的账号暂无投稿权限，请联系管理员。';
                } else {
                    $error = $this->validateAndStore($member, $memberModel, $catModel, $allowedIds);
                    if (empty($error)) {
                        $success = '投稿成功！文章将等待管理员审核后发布。';
                        header('Refresh: 2; url=' . $this->url('list'));
                    }
                }
            }

        // Pre-render error/success boxes
        $errorHtml = !empty($error) ? '<div class="error-box">' . e($error) . '</div>' : '';
        $successHtml = !empty($success) ? '<div class="success-box">' . e($success) . '</div>' : '';

        // Captcha
        $captchaHtml = '';
        if (Captcha::isEnabled('contribution')) {
            $captchaHtml = $this->renderCaptchaRow('contribution');
        }

        $this->display('member/contribution/create', [
            'member'          => $memberData,
            'error'           => $errorHtml,
            'success'         => $successHtml,
            'form_action'     => $this->url('create'),
            'category_options'=> $categoryOptions,
            'captcha_html'   => $captchaHtml,
            'list_url'        => $this->url('list'),
            'ke_path'         => '/admin/assets/kindeditor/',
            'member_sidebar'  => member_sidebar('create', $memberData),
        ]);
    }

    /**
     * 编辑投稿
     */
    public function edit() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode($this->currentUrl())]));
        }

        $member = member_current();
        $id = (int)input('id', 0, 'get');
        $memberModel = $this->model('Member');
        $memberData = $memberModel->findById($member['id']);
        $articleModel = $this->model('Article');
        $catModel = $this->model('Category');

        // Find the article and verify ownership
        $article = $articleModel->findById($id);
        if (!$article || (int)$article['member_id'] !== (int)$member['id']) {
            $this->display('member/contribution/message', [
                'title'   => '文章不存在',
                'message' => '您要编辑的文章不存在或无权编辑。',
                'back_url'=> $this->url('list'),
                'back_text' => '返回投稿列表',
                'confirm_link' => '',
                'member_sidebar' => member_sidebar('contributions', $memberData),
            ]);
            return;
        }

        $error = '';
        $success = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $error = $this->validateAndUpdate($article, $member, $memberModel, $catModel);
            if (empty($error)) {
                $success = '修改成功！';
                // Reload article
                $article = $articleModel->findById($id);
            }
        }

        // Pre-render error/success boxes
        $errorHtml = !empty($error) ? '<div class="error-box">' . e($error) . '</div>' : '';
        $successHtml = !empty($success) ? '<div class="success-box">' . e($success) . '</div>' : '';

        // Get allowed categories
        $allowedIds = $memberModel->getCategories($member['id']);
        $tree = $catModel->getTree();
        $categoryOptions = $this->renderCategoryOptions($tree, $allowedIds, (int)$article['category_id']);

        // Escape title for HTML attribute, keep content raw for textarea
        $article['title'] = e($article['title']);
        $article['keywords'] = e($article['keywords'] ?? '');
        $article['source'] = e($article['source'] ?? '');
        $article['description'] = e($article['description'] ?? '');

        $this->display('member/contribution/edit', [
            'member'           => $memberData,
            'article'          => $article,
            'error'            => $errorHtml,
            'success'          => $successHtml,
            'form_action'      => $this->url('edit', ['id' => $id]),
            'category_options' => $categoryOptions,
            'list_url'         => $this->url('list'),
            'ke_path'          => '/admin/assets/kindeditor/',
            'member_sidebar'   => member_sidebar('contributions', $memberData),
        ]);
    }

    /**
     * Delete contribution (GET with confirm)
     */
    public function delete() {
        if (!member_is_logged_in()) {
            redirect(member_url('login'));
        }

        $member = member_current();
        $id = (int)input('id', 0, 'get');
        $confirm = input('confirm', 0, 'get');

        $articleModel = $this->model('Article');
        $memberModel = $this->model('Member');
        $memberData = $memberModel->findById($member['id']);
        $article = $articleModel->findById($id);

        if (!$article || (int)$article['member_id'] !== (int)$member['id']) {
            $this->display('member/contribution/message', [
                'title'    => '文章不存在',
                'message'  => '您要删除的文章不存在或无权删除。',
                'back_url' => $this->url('list'),
                'back_text'=> '返回投稿列表',
                'confirm_link' => '',
                'member_sidebar' => member_sidebar('contributions', $memberData),
            ]);
            return;
        }

        if ($confirm) {
            $articleModel->deleteById($id);
            redirect($this->url('list'));
        }

        // Show confirmation page
        $confirmUrl = $this->url('delete', ['id' => $id, 'confirm' => 1]);
        $this->display('member/contribution/message', [
            'title'    => '确认删除',
            'message'  => '确定要删除文章「' . $article['title'] . '」吗？此操作不可恢复。',
            'back_url' => $this->url('list'),
            'back_text'=> '取消',
            'confirm_link' => '<span class="sep">|</span><a href="' . $confirmUrl . '" class="btn-danger-link">确认删除</a>',
            'member_sidebar' => member_sidebar('contributions', $memberData),
        ]);
    }

    // ===== Private helpers =====

    /**
     * Validate and store new contribution
     */
    private function validateAndStore($member, $memberModel, $catModel, $allowedIds) {
        $categoryId = (int)input('category_id', 0, 'post');
        $title = trim(strip_tags(strip_template_tags(input('title', '', 'post'))));
        $content = strip_template_tags(clean_html(input('content', '', 'post')));
        $description = trim(strip_tags(strip_template_tags(input('description', '', 'post'))));
        $keywords = trim(strip_tags(strip_template_tags(input('keywords', '', 'post'))));
        $source = trim(strip_tags(strip_template_tags(input('source', '', 'post'))));

        // 内容安全：敏感词过滤（投稿人 + 标题 + 描述 + 关键词 + 来源 + 正文）
        $filterUser = ['id' => $member['id'], 'name' => $member['display_name'] ?: $member['username']];
        $title       = filter_sensitive_words($title,       'contribution', $filterUser);
        $description = filter_sensitive_words($description, 'contribution', $filterUser);
        $keywords    = filter_sensitive_words($keywords,    'contribution', $filterUser);
        $source      = filter_sensitive_words($source,      'contribution', $filterUser);
        $content     = filter_sensitive_words($content,     'contribution', $filterUser);

        if (empty($title)) {
            return '标题不能为空';
        }
        if (mb_strlen($title) > 200) {
            return '标题不能超过200字';
        }
        if (empty($content)) {
            return '内容不能为空';
        }
        if ($categoryId <= 0) {
            return '请选择栏目';
        }
        if (!in_array($categoryId, $allowedIds)) {
            return '您无权向该栏目投稿';
        }

        // Captcha check
        if (Captcha::isEnabled('contribution')) {
            $captchaInput = input('captcha', '', 'post');
            if (!Captcha::verify($captchaInput, 'contribution')) {
                return '验证码错误或已过期';
            }
        }

        // Auto-generate description if empty
        if (empty($description)) {
            $description = truncate($content, 200);
        }

        $articleModel = $this->model('Article');
        $articleModel->insert([
            'category_id'  => $categoryId,
            'title'        => $title,
            'subtitle'     => '',
            'description'  => $description,
            'content'      => $content,
            'thumb'        => '',
            'author'       => strip_tags($member['display_name'] ?: $member['username']),
            'source'       => $source,
            'keywords'     => $keywords,
            'hits'         => 0,
            'type'         => 0,
            'sort_order'   => 0,
            'status'       => 0,  // Pending review
            'create_time'  => time(),
            'update_time'  => time(),
            'publish_time' => time(),
            'member_id'    => $member['id'],
        ]);

        return '';
    }

    /**
     * Validate and update existing contribution
     */
    private function validateAndUpdate($article, $member, $memberModel, $catModel) {
        $categoryId = (int)input('category_id', 0, 'post');
        $title = trim(strip_tags(strip_template_tags(input('title', '', 'post'))));
        $content = strip_template_tags(clean_html(input('content', '', 'post')));
        $description = trim(strip_tags(strip_template_tags(input('description', '', 'post'))));
        $keywords = trim(strip_tags(strip_template_tags(input('keywords', '', 'post'))));
        $source = trim(strip_tags(strip_template_tags(input('source', '', 'post'))));

        // 内容安全：敏感词过滤（投稿人 + 标题 + 描述 + 关键词 + 来源 + 正文）
        $filterUser = ['id' => $member['id'], 'name' => $member['display_name'] ?: $member['username']];
        $title       = filter_sensitive_words($title,       'contribution', $filterUser);
        $description = filter_sensitive_words($description, 'contribution', $filterUser);
        $keywords    = filter_sensitive_words($keywords,    'contribution', $filterUser);
        $source      = filter_sensitive_words($source,      'contribution', $filterUser);
        $content     = filter_sensitive_words($content,     'contribution', $filterUser);

        if (empty($title)) {
            return '标题不能为空';
        }
        if (mb_strlen($title) > 200) {
            return '标题不能超过200字';
        }
        if (empty($content)) {
            return '内容不能为空';
        }
        if ($categoryId <= 0) {
            return '请选择栏目';
        }

        $allowedIds = $memberModel->getCategories($member['id']);
        if (!in_array($categoryId, $allowedIds)) {
            return '您无权向该栏目投稿';
        }

        if (empty($description)) {
            $description = truncate($content, 200);
        }

        // If article was already published (status=1), reset to pending after edit
        $newStatus = ($article['status'] == 1) ? 0 : $article['status'];

        $articleModel = $this->model('Article');
        $articleModel->updateById($article['id'], [
            'category_id'  => $categoryId,
            'title'        => $title,
            'description'  => $description,
            'content'      => $content,
            'keywords'     => $keywords,
            'source'       => $source,
            'update_time'  => time(),
            'status'       => $newStatus,
        ]);

        return '';
    }

    /**
     * Render category <select> options, filtered by allowed IDs
     */
    private function renderCategoryOptions($tree, $allowedIds, $selectedId = 0) {
        $html = '';
        foreach ($tree as $cat) {
            if (!in_array((int)$cat['id'], $allowedIds)) {
                continue;
            }
            $prefix = $cat['level_prefix'];
            $sel = ((int)$cat['id'] === $selectedId) ? ' selected' : '';
            $html .= '<option value="' . (int)$cat['id'] . '"' . $sel . '>'
                   . e($prefix . $cat['name'])
                   . '</option>';
        }
        return $html;
    }

    /**
     * Render captcha row HTML
     */
    private function renderCaptchaRow($name) {
        $html = '<div class="captcha-row">';
        $html .= '<input type="text" name="captcha" class="captcha-input" placeholder="验证码" required>';
        $html .= '<img src="/captcha.php?name=' . $name . '" class="captcha-img" alt="验证码" onclick="this.src=\'/captcha.php?name=' . $name . '&_=\'+Date.now()">';
        $html .= '</div>';
        return $html;
    }

    /**
     * Render contribution list HTML with edit/delete links
     */
    private function renderList($list) {
        if (empty($list)) {
            return '<p class="no-data">暂无投稿，点击上方"我要投稿"发布你的第一篇文章。</p>';
        }
        $html = '<table class="contribution-table">';
        $html .= '<thead><tr><th>标题</th><th>栏目</th><th>状态</th><th>发布时间</th><th>操作</th></tr></thead>';
        $html .= '<tbody>';
        foreach ($list as $row) {
            $statusText = $row['status'] == 1
                ? '<span class="badge-ok">已发布</span>'
                : '<span class="badge-pending">待审核</span>';
            $time = format_time($row['create_time'], 'Y-m-d');
            $catName = !empty($row['category_name']) ? $row['category_name'] : '--';

            $editUrl = $this->url('edit', ['id' => (int)$row['id']]);
            $deleteUrl = $this->url('delete', ['id' => (int)$row['id']]);
            $viewUrl = article_url((int)$row['id']);

            $html .= '<tr>';
            $html .= '<td class="td-title"><a href="' . $viewUrl . '">' . e($row['title']) . '</a></td>';
            $html .= '<td>' . e($catName) . '</td>';
            $html .= '<td>' . $statusText . '</td>';
            $html .= '<td class="td-time">' . e($time) . '</td>';
            $html .= '<td class="td-actions">';
            $html .= '<a href="' . $editUrl . '" class="btn-link">编辑</a>';
            $html .= '<a href="' . $deleteUrl . '" class="btn-link btn-danger-link">删除</a>';
            $html .= '</td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
        return $html;
    }

    /**
     * Render pagination HTML
     */
    private function renderPagination($page, $totalPages) {
        if ($totalPages <= 1) {
            return '';
        }
        $html = '<div class="pagination">';
        for ($i = 1; $i <= $totalPages; $i++) {
            $sep = (strpos($this->url('list'), '?') !== false) ? '&' : '?';
            $url = $this->url('list') . $sep . 'page=' . $i;
            $cls = ($i === $page) ? ' class="current"' : '';
            $html .= '<a href="' . $url . '"' . $cls . '>' . $i . '</a>';
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * Generate contribution URL
     */
    private function url($action, $params = []) {
        $base = SITE_URL ?: '';
        $url = $base . '/contribution/' . $action;
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }
        return $url;
    }

    /**
     * Get current URL
     */
    private function currentUrl() {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        return $uri;
    }
}
