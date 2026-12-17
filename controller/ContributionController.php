<?php
namespace controller;

use qbcms\Core\Controller;
use qbcms\Core\Captcha;
use qbcms\Core\Database;
use qbcms\Core\FormService;

/**
 * 前台投稿控制器
 * 会员投稿功能：创建、编辑、删除自己的投稿
 *
 * URL: /contribution/list|/contribution/create|/contribution/edit|/contribution/delete
 */
class ContributionController extends Controller
{
    /**
     * 无投稿权限时的提示页（页面级入口守卫：不进入可填写页面）
     */
    private function renderNoContributionPermission() {
        $member = member_is_logged_in() ? member_current() : null;
        $memberData = $member ? $this->model('Member')->findById($member['id']) : null;
        $this->display('member/contribution/message', [
            'title'          => '暂无投稿权限',
            'message'        => '您的会员角色暂不具备投稿权限，如需投稿请联系管理员开通。',
            'back_url'       => member_url('dashboard'),
            'back_text'      => '返回会员中心',
            'confirm_link'   => '',
            'member_sidebar' => member_sidebar('contributions', $memberData),
        ]);
    }

    /**
     * 投稿列表（会员自己的投稿）
     */
    public function list() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode($this->currentUrl())]));
        }

        // 页面级权限守卫：无投稿权限时不进入投稿页面，直接给出提示
        if (!member_has_permission('contribution')) {
            $this->renderNoContributionPermission();
            return;
        }

        $member = member_current();
        $memberModel = $this->model('Member');
        $memberData = $memberModel->findById($member['id']);
        $page = max(1, (int)input('page', 1, 'get'));
        $pageSize = 15;

        // 合并两类记录：在办的业务记录（business，biz_type=contribute）+ 已落库文章（articles，
        // 已由业务记录上架者不重复展示），统一分页，避免投稿入口泛化后「待审投稿不可见」的回退。
        $items = $this->collectContributionItems((int)$member['id'], $memberModel);

        $total = count($items);
        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $pageItems = array_slice($items, ($page - 1) * $pageSize, $pageSize);

        $listHtml = $this->renderList($pageItems);
        if ((int)input('resubmitted', 0, 'get') === 1) {
            $listHtml = '<div class="success-box">已重新提交，稿件已回到「待审核」，请等待管理员处理。</div>' . $listHtml;
        }

        $this->display('member/contribution/list', [
            'member'         => $memberData,
            'list_html'      => $listHtml,
            'total'          => $total,
            'page'           => $page,
            'totalPages'     => $totalPages,
            'create_url'     => $this->url('create'),
            'dashboard_url'  => member_url('dashboard'),
            'pagination'     => $this->renderPagination($page, $totalPages),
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

        // 页面级权限守卫：无投稿权限时不进入投稿页面，直接给出提示
        if (!member_has_permission('contribution')) {
            $this->renderNoContributionPermission();
            return;
        }

        $member = member_current();
        $memberModel = $this->model('Member');
        $memberData = $memberModel->findById($member['id']);
        $catModel = $this->model('Category');

        // Get member's allowed category IDs
        $allowedIds = $memberModel->getEffectiveCategories($member['id']);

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

// 可投稿栏目：栏目开关 + 模型开关共同决定，再按会员授权过滤
        $tree = $this->postableCategoryTree($catModel);
        // 已选栏目（切换栏目走 GET、提交失败回显走 POST）：下拉要回选，避免刷新后看起来"跳回选栏目"
        $selCatId = (int)input('category_id', 0, 'post');
        if ($selCatId <= 0) {
            $selCatId = (int)input('category_id', 0, 'get');
        }
        $categoryOptions = $this->renderCategoryOptions($tree, $allowedIds, $selCatId);


        $error = '';
        $success = '';

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                // 检查投稿权限
                if (!member_has_permission('contribution')) {
                    $error = '您的账号暂无投稿权限，请联系管理员。';
                } else {
                    $error = $this->validateAndStore($member, $memberModel, $catModel, $allowedIds);
                    if (empty($error)) {
                        $success = '投稿成功！内容将等待管理员审核后发布。';
                        header('Refresh: 2; url=' . $this->url('list'));
                    }
                }
            }

        // Pre-render error/success boxes
        $errorHtml = !empty($error) ? '<div class="error-box">' . e($error) . '</div>' : '';
        $successHtml = !empty($success) ? '<div class="success-box">' . e($success) . '</div>' : '';

        // 非文章模型栏目：切到「按模型字段」的表单页（先选栏目，再填该模型的结构化字段）
        // $selCatId 已在上方解析（POST 优先，其次 GET）
        $selModel   = $selCatId > 0 ? $this->categoryModelName($catModel, $selCatId) : '';
        $isModelPost = ($selModel !== '' && $selModel !== 'article'
            && in_array($selCatId, $allowedIds)
            && $this->isPostableCategory($catModel, $selCatId));
        if ($isModelPost) {
            $values = [];
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $values = $_POST;
            }
            $modelTitle = $selModel;
            try {
                $mdef = \qbcms\Core\ModelRegistry::instance()->get($selModel);
                if (is_array($mdef) && !empty($mdef['title'])) {
                    $modelTitle = (string)$mdef['title'];
                }
            } catch (\Throwable $e) {
                $modelTitle = $selModel;
            }
$switchForm = '<form method="get" action="' . e($this->url('create')) . '" class="contribution-switch">'
                . '<label class="switch-label" for="switch-category">切换栏目</label>'
                . '<select id="switch-category" name="category_id" onchange="this.form.submit()">' . $this->renderCategoryOptions($tree, $allowedIds, (int)$selCatId) . '</select>'
                . '<noscript><button type="submit" class="btn-outline">切换</button></noscript>'
                . '<p class="switch-hint">切换栏目会按该栏目的字段重新加载表单。</p></form>';
            $this->display('member/contribution/model_form', [
                'member'           => $memberData,
                'error'            => $errorHtml,
                'success'          => $successHtml,
                'model_title'      => $modelTitle,
                'category_name'    => $this->categoryName((int)$selCatId),
                'category_options' => $this->renderCategoryOptions($tree, $allowedIds, (int)$selCatId),
                'switch_form'      => $switchForm,
                'form_action'      => $this->url('create'),
                'fields_html'      => $this->renderModelForm($selModel, $values, (int)$selCatId),
                'switch_url'       => $this->url('create'),
                'list_url'         => $this->url('list'),
                'member_sidebar'   => member_sidebar('create', $memberData),
            ]);
            return;
        }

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
            'create_url'      => $this->url('create'),
            'category_options'=> $categoryOptions,
            'captcha_html'   => $captchaHtml,
            'list_url'        => $this->url('list'),
            'ke_path'         => $this->keBasePath(),
            'image_size_limit'=> \qbcms\Core\MediaPicker::clientImageSizeLimit(),
            'editor_enabled'  => site_config('member_contribution_editor', '1') === '1' ? '1' : '',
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

        // 页面级权限守卫：无投稿权限时不进入投稿页面，直接给出提示
        if (!member_has_permission('contribution')) {
            $this->renderNoContributionPermission();
            return;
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

// Get allowed categories（投稿只支持文章类栏目）
        $allowedIds = $memberModel->getEffectiveCategories($member['id']);
        $tree = $this->postableCategoryTree($catModel);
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
            'ke_path'          => $this->keBasePath(),
            'image_size_limit'  => \qbcms\Core\MediaPicker::clientImageSizeLimit(),
            'editor_enabled'   => site_config('member_contribution_editor', '1') === '1' ? '1' : '',
            'member_sidebar'   => member_sidebar('contributions', $memberData),
        ]);
    }

    /**
     * 删除投稿
     *
     * L1 加固：删除属于状态变更，只接受 POST（token 由 Controller 构造函数中的 csrf_guard() 校验）；
     * GET 仅用于展示确认页，本身不再触发删除，避免被第三方页面以 <img>/链接等方式顺手删除。
     */
    public function delete() {
        if (!member_is_logged_in()) {
            redirect(member_url('login'));
        }

        // 页面级权限守卫：无投稿权限时不进入投稿页面，直接给出提示
        if (!member_has_permission('contribution')) {
            $this->renderNoContributionPermission();
            return;
        }

        $member = member_current();
        // 确认页通过 GET 传入 id，真正的删除请求通过 POST 提交 id
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'get');
        }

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

        // 仅 POST + confirm 才真正执行删除（token 已由 csrf_guard() 校验）
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && input('confirm', 0, 'post')) {
            $articleModel->deleteById($id);
            redirect($this->url('list'));
        }

        // GET：展示确认页；确认动作改为带 token 的 POST 表单
        $confirmForm = '<span class="sep">|</span>'
            . '<form method="post" action="' . e($this->url('delete')) . '" style="display:inline">'
            . '<input type="hidden" name="id" value="' . (int)$id . '">'
            . '<input type="hidden" name="confirm" value="1">'
            . csrf_field()
            . '<button type="submit" class="btn-danger-link">确认删除</button></form>';

        $this->display('member/contribution/message', [
            'title'    => '确认删除',
            'message'  => '确定要删除文章「' . e($article['title']) . '」吗？此操作不可恢复。',
            'back_url' => $this->url('list'),
            'back_text'=> '取消',
            'confirm_link' => $confirmForm,
            'member_sidebar' => member_sidebar('contributions', $memberData),
        ]);
    }

    /**
     * 撤回投稿（仍在待处理 / 处理中的业务记录）
     *
     * 与删除同理：状态变更只接受 POST（token 由基类 csrf_guard 校验），GET 仅展示确认页。
     */
    public function cancel() {
        if (!member_is_logged_in()) {
            redirect(member_url('login'));
        }

        if (!member_has_permission('contribution')) {
            $this->renderNoContributionPermission();
            return;
        }

        $member = member_current();
        $memberModel = $this->model('Member');
        $memberData = $memberModel->findById($member['id']);
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'get');
        }

        $bizModel = new \model\BusinessModel();
        $row = $bizModel->findForMember($id, (int)$member['id']);

        if (!$row || (string)$row['biz_type'] !== 'contribute') {
            $this->display('member/contribution/message', [
                'title'    => '记录不存在',
                'message'  => '要撤回的投稿不存在或无权操作。',
                'back_url' => $this->url('list'),
                'back_text'=> '返回投稿列表',
                'confirm_link' => '',
                'member_sidebar' => member_sidebar('contributions', $memberData),
            ]);
            return;
        }

        // 仅 POST 执行撤回
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $bizModel->cancelByMember($id, (int)$member['id']);
            redirect($this->url('list'));
        }

        // GET：展示确认页
        $confirmForm = '<span class="sep">|</span>'
            . '<form method="post" action="' . e($this->url('cancel')) . '" style="display:inline">'
            . '<input type="hidden" name="id" value="' . (int)$id . '">'
            . csrf_field()
            . '<button type="submit" class="btn-danger-link">确认撤回</button></form>';

        $this->display('member/contribution/message', [
            'title'    => '确认撤回',
            'message'  => '确定要撤回投稿「' . e($row['title']) . '」吗？撤回后可在列表中点击「修改重提」继续编辑并重新提交。',
            'back_url' => $this->url('list'),
            'back_text'=> '取消',
            'confirm_link' => $confirmForm,
            'member_sidebar' => member_sidebar('contributions', $memberData),
        ]);
    }

    /**
     * 撤回后修改并重新提交投稿
     *
     * 仅「已取消（撤回）」状态的投稿可修改重提：编辑表单回显原提交快照，
     * 提交后回写快照与标题，状态回到「待处理」，重新进入后台待审队列。
     */
    public function resubmit() {
        if (!member_is_logged_in()) {
            redirect(member_url('login', ['redirect' => urlencode($this->currentUrl())]));
        }

        // 页面级权限守卫：无投稿权限时不进入投稿页面，直接给出提示
        if (!member_has_permission('contribution')) {
            $this->renderNoContributionPermission();
            return;
        }

        $member = member_current();
        $memberId = (int)$member['id'];
        $memberModel = $this->model('Member');
        $memberData = $memberModel->findById($memberId);
        $catModel = $this->model('Category');
        $bizModel = new \model\BusinessModel();

        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'post');
        }
        $row = $id > 0 ? $bizModel->findForMember($id, $memberId) : null;

        if (!$row || (string)$row['biz_type'] !== 'contribute') {
            $this->display('member/contribution/message', [
                'title'   => '记录不存在',
                'message' => '要修改的投稿不存在或无权操作。',
                'back_url'=> $this->url('list'),
                'back_text' => '返回投稿列表',
                'confirm_link' => '',
                'member_sidebar' => member_sidebar('contributions', $memberData),
            ]);
            return;
        }

        if ((int)$row['status'] !== \qbcms\Core\Db\BusinessSchema::STATUS_CANCELED) {
            $this->display('member/contribution/message', [
                'title'   => '暂不可修改重提',
                'message' => '只有「已取消」的投稿可以修改并重新提交，当前状态为「'
                           . e(\model\BusinessModel::statusLabel((int)$row['status'])) . '」。',
                'back_url'=> $this->url('list'),
                'back_text' => '返回投稿列表',
                'confirm_link' => '',
                'member_sidebar' => member_sidebar('contributions', $memberData),
            ]);
            return;
        }

$error = '';

        // 非文章模型：按记录上的目标模型回填并校验（文章保持原有重提表单）
        $rowModel = strtolower(trim((string)(isset($row['model']) ? $row['model'] : '')));
        if ($rowModel === '') {
            $rowModel = 'article';
        }
        if ($rowModel !== 'article') {
            $mValues = $this->payloadMap($row);
            $mCat    = (int)(isset($mValues['category_id']) ? $mValues['category_id'] : 0);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $mValues = $_POST;
                $mCat    = (int)input('category_id', $mCat, 'post');
                $error   = $this->validateAndResubmitModel($row, $member, $bizModel, $rowModel, $mCat);
                if (empty($error)) {
                    redirect($this->url('list', ['resubmitted' => 1]));
                }
            }
            $mTitle = $rowModel;
            try {
                $mdef = \qbcms\Core\ModelRegistry::instance()->get($rowModel);
                if (is_array($mdef) && !empty($mdef['title'])) {
                    $mTitle = (string)$mdef['title'];
                }
            } catch (\Throwable $e) {
                $mTitle = $rowModel;
            }
            $this->display('member/contribution/model_form', [
                'member'           => $memberData,
                'error'            => !empty($error) ? '<div class="error-box">' . e($error) . '</div>' : '',
                'success'          => '',
                'model_title'      => $mTitle,
                'category_name'    => $this->categoryName($mCat),
                'category_options' => '',
                'switch_form'      => '',
                'form_action'      => $this->url('resubmit', ['id' => $id]),
                'fields_html'      => $this->renderModelForm($rowModel, $mValues, $mCat, $this->url('resubmit', ['id' => $id])),
                'switch_url'       => '',
                'list_url'         => $this->url('list'),
                'member_sidebar'   => member_sidebar('contributions', $memberData),
            ]);
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $error = $this->validateAndResubmit($row, $member, $memberModel, $bizModel);
            if (empty($error)) {
                redirect($this->url('list', ['resubmitted' => 1]));
            }
        }

        // 回显：默认取原提交快照；本次提交失败时以刚提交的内容为准
        $values = $this->payloadValues($row);
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $values['title']       = (string)input('title', $values['title'], 'post');
            $values['category_id'] = (string)input('category_id', $values['category_id'], 'post');
            $values['description'] = (string)input('description', $values['description'], 'post');
            $values['content']     = (string)input('content', $values['content'], 'post');
            $values['keywords']    = (string)input('keywords', $values['keywords'], 'post');
            $values['source']      = (string)input('source', $values['source'], 'post');
        }

        $errorHtml = !empty($error) ? '<div class="error-box">' . e($error) . '</div>' : '';

$allowedIds = $memberModel->getEffectiveCategories($memberId);
        $tree = $this->postableCategoryTree($catModel);
        $categoryOptions = $this->renderCategoryOptions($tree, $allowedIds, (int)$values['category_id']);

        // {var:} 会转义，故此处传原值；正文以 {raw:} 原样输出供编辑器接管
        $item = [
            'title'       => $values['title'],
            'description' => $values['description'],
            'keywords'    => $values['keywords'],
            'source'      => $values['source'],
            'content'     => $values['content'],
        ];

        $this->display('member/contribution/resubmit', [
            'member'           => $memberData,
            'item'             => $item,
            'error'            => $errorHtml,
            'form_action'      => $this->url('resubmit', ['id' => $id]),
            'category_options' => $categoryOptions,
            'list_url'         => $this->url('list'),
            'ke_path'          => $this->keBasePath(),
            'image_size_limit' => \qbcms\Core\MediaPicker::clientImageSizeLimit(),
            'editor_enabled'   => site_config('member_contribution_editor', '1') === '1' ? '1' : '',
            'member_sidebar'   => member_sidebar('contributions', $memberData),
        ]);
    }

    // ===== Private helpers =====

    /**
     * Validate and store new contribution
     */
    private function validateAndStore($member, $memberModel, $catModel, $allowedIds) {
        $categoryId = (int)input('category_id', 0, 'post');

        // 先按目标模型分流：非文章模型的字段结构与文章完全不同，必须在校验文章字段之前处理，
        // 否则会被「内容不能为空」这类文章规则提前拒绝。
        $postModel = $categoryId > 0 ? $this->categoryModelName($catModel, $categoryId) : '';
        if ($postModel !== '' && $postModel !== 'article') {
            if (!in_array($categoryId, $allowedIds)) {
                return '您无权向该栏目投稿';
            }
            if (!$this->isPostableCategory($catModel, $categoryId)) {
                return '该栏目当前不允许会员投稿';
            }
            return $this->validateAndStoreModel($member, $categoryId, $postModel);
        }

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
if (!$this->isPostableCategory($catModel, $categoryId)) {
            return '该栏目当前不允许会员投稿';
        }

        // 非文章模型：按目标模型的字段结构校验并写入（文章保持原有投稿表单口径）
        $postModel = $this->categoryModelName($catModel, $categoryId);
        if ($postModel !== 'article') {
            return $this->validateAndStoreModel($member, $categoryId, $postModel);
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

        // 投稿提交收口到通用机制：写入 business（biz_type=contribute），
        // 由注册表（model=article、publish=1）与表单定义驱动；管理员在工作台审核通过后
        // 按快照落 article 并直接上架。原有的栏目授权、敏感词、标题长度等投稿语义在提交前已校验。
        $forms = new FormService();
        $result = $forms->submit('contribute', [
            'title'       => $title,
            'category_id' => (string)$categoryId,
            'description' => $description,
            'content'     => $content,
            'keywords'    => $keywords,
            'source'      => $source,
        ], (int)$member['id'], [
            'model' => 'article',
            'title' => $title,
        ]);

        if (empty($result['ok'])) {
            $errors = isset($result['errors']) && is_array($result['errors']) ? $result['errors'] : [];
            $first  = '';
            foreach ($errors as $msg) {
                $first = (string)$msg;
                break;
            }
            return $first !== '' ? $first : '投稿提交失败，请稍后再试';
        }

return '';
    }

    /**
     * 非文章模型投稿：按目标模型字段校验并写入业务记录
     *
     * 写入 business（biz_type=contribute、model=目标模型）；后台业务工作台审核通过后
     * 由 BusinessAudit 按记录上的模型落库，与「像后台一样添加该模型内容」等价。
     *
     * @return string 错误信息；空串表示成功
     */
    private function validateAndStoreModel($member, $categoryId, $model) {
        if (Captcha::isEnabled('contribution')) {
            $captchaInput = input('captcha', '', 'post');
            if (!Captcha::verify($captchaInput, 'contribution')) {
                return '验证码错误或已过期';
            }
        }

        $fields = $this->modelPostFields($model);
        if (empty($fields)) {
            return '该模型暂无可供会员填写的字段';
        }
        // 复选框提交为数组，先把 $_POST 归一化，再交给统一校验；category_id 属于业务上下文，不参与字段校验
        $input = $_POST;
        unset($input['category_id']);
        foreach ($fields as $f) {
            if ($f['type'] === 'checkbox' && isset($input[$f['name']]) && is_array($input[$f['name']])) {
                $input[$f['name']] = implode(',', array_map('strval', $input[$f['name']]));
            }
            if ($f['type'] === 'bool' && !isset($input[$f['name']])) {
                $input[$f['name']] = '0';
            }
        }
        $check = (new FormService())->validate($fields, $input);
        if (empty($check['ok'])) {
            $first = '';
            foreach ($check['errors'] as $msg) {
                $first = is_scalar($msg) ? (string)$msg : '';
                if ($first !== '') {
                    break;
                }
            }
            return $first !== '' ? $first : '提交内容不完整';
        }

// 内容安全：逐个字段过滤敏感词与模板语法（上传字段只做路径白名单清洗，避免改动文件名）
        $filterUser   = ['id' => $member['id'], 'name' => $member['display_name'] ?: $member['username']];
        $uploadNames  = [];
        foreach ($fields as $fDef) {
            if (in_array($fDef['type'], ['image', 'images', 'file'], true)) {
                $uploadNames[$fDef['name']] = true;
            }
        }
        $data = [];
        foreach ($check['data'] as $name => $value) {
            $value = (string)$value;
            if (isset($uploadNames[$name])) {
                $data[$name] = $value;
                continue;
            }
            $value = strip_template_tags($value);
            $value = filter_sensitive_words($value, 'contribution', $filterUser);
            $data[$name] = $value;
        }
        $data = $this->sanitizeUploadValues($fields, $data);

        $title = '';
        foreach (['title', 'name', 'subject', 'company', 'nickname'] as $k) {
            if (isset($data[$k]) && trim((string)$data[$k]) !== '') {
                $title = trim((string)$data[$k]);
                break;
            }
        }
        if ($title === '') {
            $title = $model . '投稿 ' . date('Y-m-d H:i');
        }
        $title = mb_substr($title, 0, 255);

        $payload = FormService::buildPayload($fields, $data);
        // 栏目作为业务上下文同时写入快照：审核落库时据此写入 category_id，列表也据此显示栏目名
        $payload[] = ['name' => 'category_id', 'label' => '栏目', 'value' => (string)$categoryId];

        $formDef = (new FormService())->getDefinition('contribute');
        $id = (new \model\BusinessModel())->create([
            'biz_type'  => 'contribute',
            'model'     => $model,
            'target_id' => 0,
            'form_id'   => $formDef ? (int)$formDef['id'] : 0,
            'member_id' => (int)$member['id'],
            'title'     => $title,
            'payload'   => $payload,
        ]);
        if ($id <= 0) {
            return '投稿提交失败，请稍后再试';
        }
try {
            $row = (new \model\BusinessModel())->getById($id);
            if ($row) {
                $notifier = new \qbcms\Core\BusinessNotifier();
                $notifier->notifyCreated($row, null);
                $notifier->notifyAdminNew($row);
            }
        } catch (\Throwable $e) {
            // 通知失败不影响提交
        }
        return '';
    }

    /**
     * 栏目名称（按 id 查一次缓存）
     *
     * @param int $categoryId
     * @return string
     */
    private function categoryName($categoryId) {
        $map = $this->categoryNameMap();
        return isset($map[(int)$categoryId]) ? $map[(int)$categoryId] : '';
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

$allowedIds = $memberModel->getEffectiveCategories($member['id']);
        if (!in_array($categoryId, $allowedIds)) {
            return '您无权向该栏目投稿';
        }
        if (!$this->isPostableCategory($catModel, $categoryId)) {
            return '该栏目当前不允许会员投稿';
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
     * 从业务快照取出投稿字段（撤回后编辑回显用）
     */
    private function payloadValues($row) {
        $values = [
            'title'       => '',
            'category_id' => '',
            'description' => '',
            'content'     => '',
            'keywords'    => '',
            'source'      => '',
        ];
        foreach (\model\BusinessModel::decodePayload(isset($row['payload']) ? (string)$row['payload'] : '') as $it) {
            $name = isset($it['name']) ? (string)$it['name'] : '';
            if ($name !== '' && array_key_exists($name, $values)) {
                $values[$name] = isset($it['value']) ? (string)$it['value'] : '';
            }
        }
        return $values;
    }

/**
     * 业务快照 → name => value 映射（不做字段过滤，供按模型回填表单）
     *
     * @param array $row 业务记录
     * @return array
     */
    private function payloadMap($row) {
        $out = [];
        foreach (\model\BusinessModel::decodePayload(isset($row['payload']) ? (string)$row['payload'] : '') as $it) {
            $name = isset($it['name']) ? (string)$it['name'] : '';
            if ($name !== '') {
                $out[$name] = isset($it['value']) ? (string)$it['value'] : '';
            }
        }
        return $out;
    }

    /**
     * 非文章模型的重提校验：按记录上的目标模型字段校验并回写快照
     *
     * @return string 错误信息；空串表示成功
     */
    private function validateAndResubmitModel($row, $member, $bizModel, $model, $categoryId) {
        if ($categoryId > 0 && !$this->isPostableCategory($this->model('Category'), $categoryId)) {
            return '该栏目当前不允许会员投稿';
        }
        $fields = $this->modelPostFields($model);
        if (empty($fields)) {
            return '该模型暂无可供会员填写的字段';
        }
        $input = $_POST;
        unset($input['category_id']);
        foreach ($fields as $f) {
            if ($f['type'] === 'checkbox' && isset($input[$f['name']]) && is_array($input[$f['name']])) {
                $input[$f['name']] = implode(',', array_map('strval', $input[$f['name']]));
            }
            if ($f['type'] === 'bool' && !isset($input[$f['name']])) {
                $input[$f['name']] = '0';
            }
        }
        $check = (new FormService())->validate($fields, $input);
        if (empty($check['ok'])) {
            $first = '';
            foreach ($check['errors'] as $msg) {
                $first = is_scalar($msg) ? (string)$msg : '';
                if ($first !== '') { break; }
            }
            return $first !== '' ? $first : '提交内容不完整';
        }
$filterUser  = ['id' => $member['id'], 'name' => $member['display_name'] ?: $member['username']];
        $uploadNames = [];
        foreach ($fields as $fDef) {
            if (in_array($fDef['type'], ['image', 'images', 'file'], true)) {
                $uploadNames[$fDef['name']] = true;
            }
        }
        $data = [];
        foreach ($check['data'] as $name => $value) {
            if (isset($uploadNames[$name])) {
                $data[$name] = (string)$value;
                continue;
            }
            $data[$name] = filter_sensitive_words(strip_template_tags((string)$value), 'contribution', $filterUser);
        }
        $data = $this->sanitizeUploadValues($fields, $data);
        $title = '';
        foreach (['title', 'name', 'subject', 'company', 'nickname'] as $k) {
            if (isset($data[$k]) && trim((string)$data[$k]) !== '') {
                $title = trim((string)$data[$k]);
                break;
            }
        }
        if ($title === '') {
            $title = $model . '投稿 ' . date('Y-m-d H:i');
        }
        $payload = FormService::buildPayload($fields, $data);
        if ($categoryId > 0) {
            $payload[] = ['name' => 'category_id', 'label' => '栏目', 'value' => (string)$categoryId];
        }
        $res = $bizModel->resubmitByMember((int)$row['id'], (int)$member['id'], $payload, mb_substr($title, 0, 255));
        return empty($res['ok']) ? '重新提交失败，请稍后再试' : '';
    }

    /**
     * 校验并重新提交撤回的投稿：回写快照 + 标题，状态回到「待处理」
     */
    private function validateAndResubmit($row, $member, $memberModel, $bizModel) {
        $categoryId = (int)input('category_id', 0, 'post');
        $title = trim(strip_tags(strip_template_tags(input('title', '', 'post'))));
        $content = strip_template_tags(clean_html(input('content', '', 'post')));
        $description = trim(strip_tags(strip_template_tags(input('description', '', 'post'))));
        $keywords = trim(strip_tags(strip_template_tags(input('keywords', '', 'post'))));
        $source = trim(strip_tags(strip_template_tags(input('source', '', 'post'))));

        // 内容安全：敏感词过滤（与新建投稿同口径）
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

$allowedIds = $memberModel->getEffectiveCategories($member['id']);
        if (!in_array($categoryId, $allowedIds)) {
            return '您无权向该栏目投稿';
        }
        if (!$this->isPostableCategory($this->model('Category'), $categoryId)) {
            return '该栏目当前不允许会员投稿';
        }

        if (empty($description)) {
            $description = truncate($content, 200);
        }

        // 快照结构与新建投稿一致（与表单定义同构）
        $forms   = new FormService();
        $fields  = $forms->fieldsFor('contribute');
        $payload = FormService::buildPayload($fields, [
            'title'       => $title,
            'category_id' => (string)$categoryId,
            'description' => $description,
            'content'     => $content,
            'keywords'    => $keywords,
            'source'      => $source,
        ]);

        $res = $bizModel->resubmitByMember((int)$row['id'], (int)$member['id'], $payload, $title);
        if (empty($res['ok'])) {
            return '重新提交失败，请稍后再试';
        }
        return '';
    }

    /**
     * Render category <select> options, filtered by allowed IDs
     */
    private function renderCategoryOptions($tree, $allowedIds, $selectedId = 0) {
        // 树已经 postableCategoryTree() 按 member_post 筛选分层（祖先允许则后代继承）。
        // 前台父栏目一律不可选（value 为空 + disabled），仅作层级标题；只有叶子栏目（不含子栏目）可投稿。
        $allowed = array_map('intval', $allowedIds);
        $walk = function ($nodes) use (&$walk, $allowed, $selectedId) {
            $out = '';
            foreach ($nodes as $cat) {
                $id = (int)$cat['id'];
                $label = $cat['level_prefix'] . $cat['name']
                       . ((isset($cat['is_visible']) && (int)$cat['is_visible'] !== 1) ? '（导航隐藏）' : '');
                // 先转义纯文本，再把每级 |-- 前缀换成缩进空格（&nbsp; 不被折叠），层次更分明
                $label = str_replace('|--', '&nbsp;&nbsp;|--', e($label));
                if (!empty($cat['_leaf'])) {
                    // 叶子栏目：必须在会员被授权列表内才可投稿
                    if (!in_array($id, $allowed, true)) {
                        continue;
                    }
                    $sel = ($id === (int)$selectedId) ? ' selected' : '';
                    $out .= '<option value="' . $id . '"' . $sel . '>' . $label . '</option>';
                } else {
                    // 父栏目：先显示父、再递归显示子；父本身不可选，仅当后代有可投稿栏目时才显示
                    $sub = $walk($cat['_children']);
                    if ($sub === '') {
                        continue;
                    }
                    $out .= '<option value="" disabled>' . $label . '</option>' . $sub;
                }
            }
            return $out;
        };
        return $walk($tree);
    }

/**
     * 投稿可选栏目树：与后台「新增文章」同一套系统栏目树（文章模型，含父/子栏目）。
     * 哪些栏目最终进入下拉由 renderCategoryOptions() 按会员授权 allowedIds 过滤。
     *
     * @param mixed $catModel 栏目模型
     * @return array 按层级平铺、含 level / level_prefix
     */
    private function postableCategoryTree($catModel) {
        // 与后台「新增文章」同源的系统文章栏目树，按 member_post 允许投稿筛选并分层。
        // 筛选规则（自底向上，同后台）：祖先允许投稿则后代继承；整枝都不允许则剔除。
        $flat = $catModel->getTreeByModel('article', 0, 0, false);

        // 按 parent_id 还原嵌套树，并标记叶子
        $byParent = [];
        foreach ($flat as $cat) {
            $pid = (int)(isset($cat['parent_id']) ? $cat['parent_id'] : 0);
            $byParent[$pid][] = $cat;
        }
        $build = function ($pid) use (&$build, $byParent) {
            $nodes = [];
            foreach (isset($byParent[$pid]) ? $byParent[$pid] : [] as $cat) {
                $cat['_children'] = $build((int)$cat['id']);
                $cat['_leaf'] = empty($cat['_children']);
                $nodes[] = $cat;
            }
            return $nodes;
        };
        $tree = $build(0);

        // 自底向上筛选；返回 [保留节点, 子树内是否存在自身 member_post=1 的节点]
        $filter = function ($nodes, $ancestorAllow) use (&$filter) {
            $kept = [];
            $anyAllow = false;
            foreach ($nodes as $node) {
                $selfAllow = ((int)(isset($node['member_post']) ? $node['member_post'] : 0) === 1);
                list($childKept, $childAny) = $filter($node['_children'], $ancestorAllow || $selfAllow);
                $anyAllow = $anyAllow || $selfAllow || $childAny;
                if (!$selfAllow && !$ancestorAllow && !$childAny) {
                    continue;
                }
                $node['_children'] = $childKept;
                $node['_leaf'] = empty($childKept);
                $node['_postable'] = ($selfAllow || $ancestorAllow);
                $kept[] = $node;
            }
            return [$kept, $anyAllow];
        };
        list($result, $_) = $filter($tree, false);
        return $result;
    }

    /**
     * 模型是否允许前台投稿（异常时按 article 默认口径兜底）
     *
     * @param string $model
     * @return bool
     */
    private function modelAllowsMemberPost($model) {
        try {
            return \qbcms\Core\ModelRegistry::instance()->allowsMemberPost((string)$model);
        } catch (\Throwable $e) {
            return ((string)$model === 'article');
        }
    }

    /**
     * 指定栏目是否可投稿（提交/编辑/重提的服务端兜底校验）
     *
     * @param mixed $catModel
     * @param int   $categoryId
     * @return bool
     */
    private function isPostableCategory($catModel, $categoryId) {
        $categoryId = (int)$categoryId;
        if ($categoryId <= 0) {
            return false;
        }
        $row = $catModel->findById($categoryId);
        if (!$row) {
            return false;
        }
        // 顺应系统栏目树口径：不再用栏目的 member_post 字段过滤，只按模型是否允许前台投稿判定
        $model = strtolower(trim((string)(isset($row['model']) ? $row['model'] : 'article')));
        return $this->modelAllowsMemberPost($model);
    }

    /**
     * 栏目对应的内容模型（不存在时返回空串）
     *
     * @param mixed $catModel
     * @param int   $categoryId
     * @return string
     */
    private function categoryModelName($catModel, $categoryId) {
        $categoryId = (int)$categoryId;
        if ($categoryId <= 0) {
            return '';
        }
        $row = $catModel->findById($categoryId);
        if (!$row) {
            return '';
        }
        $model = strtolower(trim((string)(isset($row['model']) ? $row['model'] : 'article')));
        return $model !== '' ? $model : 'article';
    }

    /**
     * 会员投稿可填写的模型字段（按模型定义生成 FormService 口径的字段清单）
     *
     * 排除系统托管列（状态/点击/时间/归属/置顶推荐等）与图片附件类字段：
     * 会员端只做结构化文本填写，图片与附件由管理员在审核后补充。
     *
     * @param string $model
     * @return array [{name,label,type,required,options,placeholder}]
     */
    private function modelPostFields($model) {
        $skipNames = [
            'id', 'category_id', 'topic_id', 'member_id', 'member_only', 'status',
            'hits', 'sort_order', 'publish_time', 'create_time', 'update_time',
            'is_top', 'is_recommend', 'type', 'seo_title',
        ];
        $allowTypes = ['text', 'textarea', 'editor', 'number', 'select', 'radio', 'checkbox', 'date', 'datetime', 'email', 'url', 'bool', 'image', 'images', 'file'];
        $fields = [];
        try {
            $dm = \qbcms\Core\DynamicModel::of((string)$model);
            $defs = $dm->fields();
        } catch (\Throwable $e) {
            return $fields;
        }
        foreach ($defs as $name => $def) {
            $name = (string)$name;
            $type = isset($def['type']) ? (string)$def['type'] : 'text';
            $type = ($type === 'int' || $type === 'bigint' || $type === 'decimal' || $type === 'float') ? 'number' : $type;
            // url 记入「单行文本」：FormService 无 url 类型，会员端按文本填写即可（后台仍按 url 列校验长度）
            if ($type === 'url') {
                $type = 'text';
            }
            if (in_array($name, $skipNames, true) || !in_array($type, $allowTypes, true)) {
                continue;
            }
            $label = isset($def['label']) && $def['label'] !== '' ? (string)$def['label'] : $name;
            $options = [];
            if (isset($def['options']) && is_array($def['options'])) {
                foreach ($def['options'] as $k => $v) {
                    $options[] = is_array($v) ? (string)(isset($v['value']) ? $v['value'] : '') : (string)$v;
                }
            }
            $fields[] = [
                'name'        => $name,
                'label'       => $label,
                'type'        => $type,
                'required'    => !empty($def['required']),
                'options'     => $options,
                'placeholder' => '',
            ];
        }
        return $fields;
    }

    /**
     * 渲染模型投稿表单（会员端）
     *
     * @param string $model  模型标识
     * @param array  $values 回填值（name => value）
     * @param int    $categoryId 已选栏目
     * @return string
     */
    private function renderModelForm($model, array $values = [], $categoryId = 0, $action = '') {
        $fields = $this->modelPostFields($model);
        $h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
        if ($action === '') { $action = $this->url('create'); }
$html = '<form action="' . $h($action) . '" method="post" class="contribution-form">';
        $html .= '<input type="hidden" name="category_id" value="' . (int)$categoryId . '">';
        if (function_exists('csrf_field')) {
            $html .= csrf_field();
        }
        // 蜜罐：正常用户不可见、不会填写；服务端 validate() 命中即拒绝
        $html .= '<div style="position:absolute;left:-9999px;top:-9999px;height:0;overflow:hidden;" aria-hidden="true">'
               . '<input type="text" name="_form_hp" value="" tabindex="-1" autocomplete="off"></div>';
        foreach ($fields as $f) {
            $name  = $f['name'];
            $label = $f['label'];
            $val   = isset($values[$name]) ? (string)$values[$name] : '';
            $req   = !empty($f['required']) ? ' required' : '';
            $html .= '<div class="form-group">';
            $html .= '<label>' . $h($label) . (!empty($f['required']) ? ' <span class="required">*</span>' : '') . '</label>';
            switch ($f['type']) {
                case 'textarea':
                case 'editor':
                    $html .= '<textarea name="' . $h($name) . '" rows="8" style="width:100%;"' . $req . '>' . $h($val) . '</textarea>';
                    break;
                case 'checkbox':
                    if (empty($f['options'])) {
                        $html .= '<input type="text" name="' . $h($name) . '" value="' . $h($val) . '"' . $req . '>';
                        break;
                    }
                    $picked = $val === '' ? [] : array_map('trim', explode(',', $val));
                    foreach ($f['options'] as $opt) {
                        $html .= '<label style="display:inline-block;margin-right:14px;font-weight:normal;">'
                               . '<input type="checkbox" name="' . $h($name) . '[]" value="' . $h($opt) . '"'
                               . (in_array($opt, $picked, true) ? ' checked' : '') . '> ' . $h($opt) . '</label>';
                    }
                    break;
                case 'select':
                case 'radio':
                    if ($f['type'] === 'radio') {
                        foreach ($f['options'] as $opt) {
                            $html .= '<label style="display:inline-block;margin-right:14px;font-weight:normal;">'
                                   . '<input type="radio" name="' . $h($name) . '" value="' . $h($opt) . '"'
                                   . ($opt === $val ? ' checked' : '') . $req . '> ' . $h($opt) . '</label>';
                        }
                        break;
                    }
                    $html .= '<select name="' . $h($name) . '"' . $req . '><option value="">请选择</option>';
                    foreach ($f['options'] as $opt) {
                        $html .= '<option value="' . $h($opt) . '"' . ($opt === $val ? ' selected' : '') . '>' . $h($opt) . '</option>';
                    }
                    $html .= '</select>';
                    break;
                case 'bool':
                    $html .= '<label style="font-weight:normal;"><input type="checkbox" name="' . $h($name) . '" value="1"'
                           . ($val === '1' ? ' checked' : '') . '> 是</label>';
                    break;
                case 'date':
                    $html .= '<input type="date" name="' . $h($name) . '" value="' . $h($val) . '"' . $req . '>';
                    break;
                case 'datetime':
                    $html .= '<input type="text" name="' . $h($name) . '" value="' . $h($val) . '" placeholder="YYYY-MM-DD HH:MM"' . $req . '>';
                    break;
                case 'number':
                    $html .= '<input type="number" step="any" name="' . $h($name) . '" value="' . $h($val) . '"' . $req . '>';
                    break;
case 'email':
                    $html .= '<input type="email" name="' . $h($name) . '" value="' . $h($val) . '"' . $req . '>';
                    break;
                case 'image':
                case 'images':
                case 'file':
                    $isFile  = ($f['type'] === 'file');
                    $isMulti = ($f['type'] === 'images');
                    $kind    = $isFile ? 'file' : 'image';
                    $limit   = $isMulti ? 3 : 1;
                    $html .= '<input type="file" class="cm-up" data-kind="' . $kind . '" data-multi="' . ($isMulti ? 1 : 0) . '"'
                           . ' data-max="' . $limit . '" data-target="' . $h($name) . '" data-model="' . $h($model) . '"'
                           . ($isFile ? '' : ' accept="image/*"') . '>';
                    $html .= '<input type="hidden" name="' . $h($name) . '" id="upv_' . $h($name) . '" value="' . $h($val) . '">';
                    $html .= '<div class="cm-up-list" id="upl_' . $h($name) . '">';
                    if ($val !== '') {
                        $urls = $isMulti ? array_filter(array_map('trim', explode(',', $val))) : [$val];
                        foreach ($urls as $u) {
                            $html .= $isFile
                                ? '<a href="' . $h($u) . '" target="_blank" style="margin-right:8px;">已上传附件</a>'
                                : '<img src="' . $h($u) . '" style="max-width:96px;margin:6px 8px 0 0;border-radius:6px;vertical-align:top;">';
                        }
                    }
                    $html .= '</div><span class="cm-up-status" id="ups_' . $h($name) . '"></span>';
                    break;
                default:
                    $html .= '<input type="text" name="' . $h($name) . '" value="' . $h($val) . '"' . $req . '>';
                    break;
            }
            $html .= '</div>';
        }
        $html .= $this->modelFormUploadJs();
        $html .= '<div class="form-actions">'
               . '<button type="submit" class="btn-submit">提交投稿</button>'
               . '<a href="' . $h($this->url('list')) . '" class="btn-outline">返回列表</a>'
               . '</div>';
        $html .= '</form>';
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
     * 汇总会员的「投稿」条目：在办业务记录（business:contribute）+ 已落库文章（articles）
     *
     * 已由业务记录上架的文章（business.target_id == article.id）不再重复展示，
     * 避免同一条投稿在「业务已完成」与「已发布文章」两处出现两份。
     * 返回按时间倒序的归一化条目数组：{kind,id,title,category,status,status_text,time,target_id,note}
     */
    private function collectContributionItems($memberId, $memberModel) {
        $items = [];

        $bizRows = (new \model\BusinessModel())->listForMember($memberId, 'contribute', 500, 0);
        $linkedArticleIds = [];
        foreach ($bizRows as $b) {
            $tid = isset($b['target_id']) ? (int)$b['target_id'] : 0;
            if ($tid > 0) {
                $linkedArticleIds[$tid] = true;
            }
        }

        $catNames = $this->categoryNameMap();

        foreach ($bizRows as $b) {
            $status  = (int)$b['status'];
            $items[] = [
                'kind'        => 'biz',
                'id'          => (int)$b['id'],
                'title'       => (string)$b['title'],
                'category'    => $this->payloadCategoryName($b, $catNames),
                'status'      => $status,
                'status_text' => \model\BusinessModel::statusLabel($status),
                'time'        => (int)$b['create_time'],
                'target_id'   => isset($b['target_id']) ? (int)$b['target_id'] : 0,
                'note'        => isset($b['admin_note']) ? (string)$b['admin_note'] : '',
            ];
        }

        $articles = $memberModel->getMemberArticles($memberId, 1, 500);
        foreach ($articles['list'] as $a) {
            if (isset($linkedArticleIds[(int)$a['id']])) {
                continue;
            }
            $status  = (int)$a['status'];
            $items[] = [
                'kind'        => 'article',
                'id'          => (int)$a['id'],
                'title'       => (string)$a['title'],
                'category'    => !empty($a['category_name']) ? (string)$a['category_name'] : '',
                'status'      => $status,
                'status_text' => $status === 1 ? '已发布' : '待审核',
                'time'        => (int)$a['create_time'],
                'target_id'   => (int)$a['id'],
                'note'        => '',
            ];
        }

        usort($items, function ($x, $y) {
            return $y['time'] <=> $x['time'];
        });
        return $items;
    }

/**
     * 会员投稿表单的上传脚本：图片/图集/附件上传到 /business/upload，成功回填隐藏域
     *
     * @return string
     */
    private function modelFormUploadJs() {
        return <<<'HTML'
<script>
(function () {
    if (window.__cmUpBound) { return; }
    window.__cmUpBound = true;
    var inputs = document.querySelectorAll('.cm-up');
    for (var i = 0; i < inputs.length; i++) {
        (function (inp) {
            inp.addEventListener('change', function () {
                var kind   = inp.getAttribute('data-kind') || 'image';
                var multi  = inp.getAttribute('data-multi') === '1';
                var max    = parseInt(inp.getAttribute('data-max') || (multi ? '3' : '1'), 10);
                var target = inp.getAttribute('data-target');
                var model  = inp.getAttribute('data-model') || '';
                var valEl  = document.getElementById('upv_' + target);
                var listEl = document.getElementById('upl_' + target);
                var stEl   = document.getElementById('ups_' + target);
                if (!valEl) { return; }
                var files = inp.files ? Array.prototype.slice.call(inp.files) : [];
                if (!files.length) { return; }
                var cur = (valEl.value || '').split(',').filter(function (x) { return x !== ''; });
                var room = multi ? (max - cur.length) : 1;
                if (room <= 0) {
                    if (stEl) { stEl.textContent = '已达数量上限（最多 ' + max + ' 个）'; }
                    return;
                }
                files = files.slice(0, room);
                var pending = files.length;
                if (stEl) { stEl.textContent = '上传中…'; }
                files.forEach(function (file) {
                    var fd = new FormData();
                    fd.append('file', file);
                    fd.append('biz_type', 'contribute');
                    fd.append('model', model);
                    fd.append('kind', kind);
                    fetch('/business/upload', {
                        method: 'POST',
                        body: fd,
                        headers: { 'X-CSRF-Token': window.QBCMS_CSRF || '' },
                        credentials: 'same-origin'
                    }).then(function (r) { return r.json(); }).then(function (res) {
                        pending--;
                        if (!res || !res.success) {
                            if (stEl) { stEl.textContent = (res && res.message) ? res.message : '上传失败'; }
                            return;
                        }
                        if (!multi) {
                            valEl.value = res.url;
                            if (listEl) { listEl.innerHTML = ''; }
                            if (kind === 'image') {
                                var img = document.createElement('img');
                                img.src = res.url;
                                img.style.cssText = 'max-width:96px;margin:6px 8px 0 0;border-radius:6px;vertical-align:top;';
                                if (listEl) { listEl.appendChild(img); }
                            } else if (listEl) {
                                var a = document.createElement('a');
                                a.href = res.url; a.target = '_blank'; a.textContent = '已上传附件';
                                listEl.appendChild(a);
                            }
                        } else {
                            var arr = (valEl.value || '').split(',').filter(function (x) { return x !== ''; });
                            arr.push(res.url);
                            valEl.value = arr.join(',');
                            if (listEl && kind === 'image') {
                                var im = document.createElement('img');
                                im.src = res.url;
                                im.style.cssText = 'max-width:96px;margin:6px 8px 0 0;border-radius:6px;vertical-align:top;';
                                listEl.appendChild(im);
                            }
                        }
                        if (stEl && pending <= 0) { stEl.textContent = '已上传'; }
                    }).catch(function () {
                        pending--;
                        if (stEl) { stEl.textContent = '上传失败，请重试'; }
                    });
                });
                inp.value = '';
            });
        })(inputs[i]);
    }
})();
</script>
HTML;
    }

    /**
     * 上传字段值清洗：只接受本站 uploads 路径，图集最多 3 个，其余丢弃
     *
     * @param array $fields 字段清单
     * @param array $data   已校验的数据
     * @return array
     */
    private function sanitizeUploadValues(array $fields, array $data) {
        foreach ($fields as $f) {
            $name = $f['name'];
            $type = isset($f['type']) ? (string)$f['type'] : '';
            if (!in_array($type, ['image', 'images', 'file'], true) || !isset($data[$name])) {
                continue;
            }
            $raw  = trim((string)$data[$name]);
            $urls = $raw === '' ? [] : preg_split('/\s*,\s*/', $raw);
            $out  = [];
            foreach ($urls as $u) {
                $u = trim((string)$u);
                if ($u === '' || !preg_match('#^/uploads/[A-Za-z0-9_\-./]+$#', $u)) {
                    continue;
                }
                $out[] = $u;
                if ($type === 'images' && count($out) >= 3) {
                    break;
                }
            }
            $data[$name] = implode(',', $out);
        }
        return $data;
    }

    /**
     * 栏目 id => 名称（一次查询，供列表展示栏目名）
     */
    private function categoryNameMap() {
        $map = [];
        try {
            $db = Database::getInstance();
            $rows = $db->fetchAll('SELECT id, name FROM ' . $db->table('categories'));
            foreach ($rows as $c) {
                $map[(int)$c['id']] = (string)$c['name'];
            }
        } catch (\Throwable $e) {
            $map = [];
        }
        return $map;
    }

    /**
     * 从业务快照中取 category_id 对应的栏目名
     */
    private function payloadCategoryName($bizRow, $catNames) {
        foreach (\model\BusinessModel::decodePayload(isset($bizRow['payload']) ? $bizRow['payload'] : '') as $it) {
            if (isset($it['name']) && $it['name'] === 'category_id') {
                $cid = (int)(isset($it['value']) ? $it['value'] : 0);
                return isset($catNames[$cid]) ? $catNames[$cid] : '';
            }
        }
        return '';
    }

    /**
     * 状态徽标（业务记录用统一状态机文案；文章用发布/待审）
     */
    private function statusBadge($kind, $status) {
        $status = (int)$status;
        if ($kind === 'article') {
            return $status === 1
                ? '<span class="badge-ok">已发布</span>'
                : '<span class="badge-pending">待审核</span>';
        }
        $text = \model\BusinessModel::statusLabel($status);
        $cls  = ($status === 2) ? 'badge-ok' : 'badge-pending';
        return '<span class="' . $cls . '">' . e($text) . '</span>';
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
            $time    = format_time($row['time'], 'Y-m-d');
            $catName = ($row['category'] !== '') ? $row['category'] : '--';
            $statusText = $this->statusBadge($row['kind'], $row['status']);

            $html .= '<tr>';

            if ($row['kind'] === 'article') {
                $viewUrl   = article_url((int)$row['id']);
                $editUrl   = $this->url('edit', ['id' => (int)$row['id']]);
                $deleteUrl = $this->url('delete', ['id' => (int)$row['id']]);
                $html .= '<td class="td-title"><a href="' . $viewUrl . '">' . e($row['title']) . '</a></td>';
                $html .= '<td>' . e($catName) . '</td>';
                $html .= '<td>' . $statusText . '</td>';
                $html .= '<td class="td-time">' . e($time) . '</td>';
                $html .= '<td class="td-actions">'
                       . '<a href="' . $editUrl . '" class="btn-link">编辑</a>'
                       . '<a href="' . $deleteUrl . '" class="btn-link btn-danger-link">删除</a>'
                       . '</td>';
            } else {
                $tid = (int)$row['target_id'];
                $titleHtml = $tid > 0
                    ? '<a href="' . article_url($tid) . '">' . e($row['title']) . '</a>'
                    : e($row['title']);
                $actions = '';
                if (in_array((int)$row['status'], [0, 1], true)) {
                    $actions .= '<form method="post" action="' . e($this->url('cancel', ['id' => (int)$row['id']])) . '"'
                              . ' style="display:inline" onsubmit="return confirm(\'确定撤回这条投稿吗？\');">'
                              . csrf_field()
                              . '<button type="submit" class="btn-link btn-danger-link">撤回</button></form>';
                } elseif ((int)$row['status'] === \qbcms\Core\Db\BusinessSchema::STATUS_CANCELED) {
                    $actions .= '<a href="' . e($this->url('resubmit', ['id' => (int)$row['id']])) . '" class="btn-link">修改重提</a>';
                }
                $html .= '<td class="td-title">' . $titleHtml . '</td>';
                $html .= '<td>' . e($catName) . '</td>';
                $html .= '<td>' . $statusText . '</td>';
                $html .= '<td class="td-time">' . e($time) . '</td>';
                $html .= '<td class="td-actions">' . $actions . '</td>';
            }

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

    /**
     * KindEditor 静态资源基础路径
     *
     * 后台目录名可能被改名（config.php 中的 ADMIN_DIR，如 qb / rdgl），
     * 前台页面引用后台静态资源必须用 ADMIN_DIR 动态拼装：
     * 硬编码 /admin/ 会在后台改名后 404，导致前台富文本编辑器脚本无法加载。
     */
    private function keBasePath() {
        $adminDir = (defined('ADMIN_DIR') && ADMIN_DIR !== '') ? ADMIN_DIR : 'admin';
        return '/' . $adminDir . '/assets/kindeditor/';
    }
}
