<?php
namespace controller;

use qbcms\Core\ContentCapabilities;
use qbcms\Core\Controller;
use qbcms\Core\Captcha;
use qbcms\Core\DynamicModel;

/**
 * 前台文章页控制器
 * URL: /{栏目别名}/{id}.html（如 /news/1.html）或 index.php?c=Article&a=index&id=1
 * 兼容：旧地址 /article-{id}.html 由 Router 301 重定向到栏目地址。
 */
class ArticleController extends Controller
{
    public function index() {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(url('Home'));
        }

        $articleModel = $this->model('Article');
        $article = $articleModel->findById($id);

        if (!$article || $article['status'] != 1) {
            $this->show404();
        }

        // 栏目作用域：由 /{栏目别名}/{id}.html 传入，归属不符按越权处理
        $scopeCatId = (int)input('category_id', 0, 'get');
        if ($scopeCatId > 0 && (int)$article['category_id'] > 0
            && (int)$article['category_id'] !== $scopeCatId) {
            $this->show404();
        }

        // 增加浏览量（静态生成时不计入，避免每次重建静态文件批量刷量）
        if (empty($_GET['_static_generate'])) {
            $articleModel->incrementHits($id);
        }

        // 获取栏目信息
        $catModel = $this->model('Category');
        $category = $catModel->findById($article['category_id']);
        $navCats = $catModel->getChildren(0);

        // 面包屑导航（HTML + JSON-LD）
        $breadcrumbHtml = '<a href="/">首页</a> &raquo; ';
        $schemaItems = [['name' => '首页', 'url' => '/']];
        if ($category) {
            $breadcrumb = $catModel->getBreadcrumb($category['id']);
            foreach ($breadcrumb as $cat) {
                $breadcrumbHtml .= '<a href="' . list_url($cat['id']) . '">' . e($cat['name']) . '</a>';
                $schemaItems[] = ['name' => $cat['name'], 'url' => list_url($cat['id'])];
                if ($cat['id'] != $category['id']) {
                    $breadcrumbHtml .= ' &raquo; ';
                }
            }
            $breadcrumbHtml .= ' &raquo; ';
        }
        $breadcrumbHtml .= '<span>' . e($article['title']) . '</span>';
        $schemaItems[] = ['name' => $article['title'], 'url' => ''];
        $breadcrumbSchema = breadcrumb_schema($schemaItems);

        // 上一篇/下一篇
        $prev = $articleModel->getPrev($id, $article['category_id']);
        $next = $articleModel->getNext($id, $article['category_id']);

        // 格式化文章数据
        $article['author'] = !empty($article['author']) ? $article['author'] : '佚名';
        $article['source'] = !empty($article['source']) ? $article['source'] : site_config('site_name', '');
        $article['time'] = format_time($article['create_time'], 'Y-m-d H:i');
        $article['date'] = format_time($article['create_time'], 'Y-m-d');
        $article['cat_name'] = $category ? $category['name'] : '';
        $article['cat_url'] = $category ? list_url($category['id']) : '';
        $article['prev_url'] = $prev ? article_url($prev['id']) : '';
        $article['prev_title'] = $prev ? $prev['title'] : '';
        $article['next_url'] = $next ? article_url($next['id']) : '';
        $article['next_title'] = $next ? $next['title'] : '';

        // 获取所属专题信息
        $topicInfo = null;
        $topicLinkHtml = '';
        if (!empty($article['topic_id'])) {
            $topicModel = $this->model('Topic');
            $topicInfo = $topicModel->findById($article['topic_id']);
            if ($topicInfo && $topicInfo['status'] == 1) {
                $topicLinkHtml = '<span class="topic">专题：<a href="' . topic_url($topicInfo['id']) . '">' . e($topicInfo['title']) . '</a></span>';
            }
        }
        $article['topic_link'] = $topicLinkHtml;

        // ===== 文章标签 =====
        $articleTagModel = $this->model('ArticleTag');
        $tagData = $articleTagModel->getTagsByArticle($id);
        $tagsHtml = '';
        if (!empty($tagData['list'])) {
            foreach ($tagData['list'] as $t) {
                $tagsHtml .= '<a href="' . tag_url($t['name']) . '" class="article-tag-link">' . e($t['name']) . '</a>';
            }
        }

        // ===== 相关文章（按共享标签数排序） =====
        $related = $articleTagModel->getRelatedArticles($id, 6);
        $relatedHtml = '';
        if (!empty($related)) {
            foreach ($related as $r) {
                $rUrl = article_url($r['id']);
                $rTitle = e($r['title']);
                $relatedHtml .= '<li><a href="' . $rUrl . '">' . $rTitle . '</a></li>';
            }
        } else {
            $relatedHtml = '<li style="color:#999;">暂无相关文章</li>';
        }

        // ===== 点赞/收藏数据（传递给模板渲染按钮） =====
        $likeModel = $this->model('ArticleLike');
        $favModel  = $this->model('ArticleFavorite');
        $clientIp  = get_client_ip();
        $memberId  = 0;
        if (member_is_logged_in()) {
            $member = member_current();
            $memberId = (int)$member['id'];
        }
        $likeCount   = $likeModel->getLikeCount($id);
        $isLiked     = $likeModel->isLiked($id, $memberId, $clientIp);
        $isFavorited = ($memberId > 0) ? $favModel->isFavorited($id, $memberId) : false;
        $favCount    = $favModel->getFavoriteCount($id);
        // 会员是否拥有收藏权限（控制按钮可点击性）
        $canFavorite = member_is_logged_in() && member_has_permission('favorite');

        // ===== 评论功能 =====
        $commentMsg = '';
        $commentError = '';

        // 处理评论提交
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && input('action', '', 'post') === 'comment') {
            $result = $this->handleComment($id);
            if ($result === true) {
                $commentMsg = '评论发表成功！';
            } else {
                $commentError = $result;
            }
        }

        // ===== 会员专属文章权限控制：非会员不返回正文（防源码泄露） =====
        // 生效域有两层，取并集：记录级 member_only（单篇）与栏目级 member_read（整栏目）。
        // 栏目级只限制详情正文，列表、搜索、标签与站点地图的收录口径不变（仍照常展示）。
        // 受限且未登录时物理截断 content 字段，确保正文不出现在 HTML 源码中；
        // 模板层据标志显示登录提示，JS 端另有 Api::articleContent 做二次权限校验（动态注入）。
        $memberRestricted = false;
        // 受限判定与 Api::articleContent 同口径：记录级 member_only 恒生效，
        // 栏目层按「开关 + 人群（角色白名单）」判定（任一层受限即受限）。
        $memberOnly       = ContentCapabilities::articleRestricted($article, $category) ? 1 : 0;
        // 回写有效值：模板 data-member-only 与前端二次校验闸门据此判断
        $article['member_only'] = $memberOnly;
        if ($memberOnly) {
            $memberRestricted = true;
            $article['content'] = '';
        }

        // ===== 静态生成模式下会员文章正文留空 =====
        // 模板引擎仅支持简单布尔变量，此处预计算组合标志：
        // 静态生成（StaticHtml 注入 _static_generate）且文章为会员专属时，
        // 骨架 HTML 不含正文，由前端 JS 调用 Api::articleContent 动态注入。
        $isStaticGen    = !empty($_GET['_static_generate']);
        $isMemberArticle = ($memberOnly === 1);
        $staticMemberLoading = $isStaticGen && $isMemberArticle;

        // 加载评论列表
        $commentModel = $this->model('Comment');
        $comments = $commentModel->getByArticle($id);

        // 预渲染评论列表 HTML
        $commentsHtml = $this->renderCommentsList($comments);

        // 预渲染评论表单 HTML
        $captchaEnabled = Captcha::isEnabled('comment');
        $commentFormHtml = $this->renderCommentForm($id, $captchaEnabled);

        // 确定模板
        $template = 'article';
        if ($category && !empty($category['article_template'])) {
            $template = $category['article_template'];
        }

        $this->display($template, [
            'article'               => $article,
            'category'              => $category,
            'breadcrumb'            => $breadcrumbHtml,
            'breadcrumb_schema'     => $breadcrumbSchema,
            'navCats'               => $navCats,
            'comments_html'         => $commentsHtml,
            'comment_form'          => $commentFormHtml,
            'comment_msg'           => $commentMsg,
            'comment_error'         => $commentError,
            'captcha_enabled'       => $captchaEnabled,
            'topic'                 => $topicInfo,
            'article_tags_html'     => $tagsHtml,
            'related_articles_html' => $relatedHtml,
            'like_count'            => $likeCount,
            'is_liked'              => $isLiked,
            'fav_count'             => $favCount,
            'is_favorited'          => $isFavorited,
            'can_favorite'          => $canFavorite,
            'is_logged_in'          => member_is_logged_in(),
            'member_restricted'     => $memberRestricted,
            'is_static'             => $isStaticGen,
            'static_member_loading' => $staticMemberLoading,
        ]);
    }

    /**
     * 预渲染评论列表 HTML
     */
    private function renderCommentsList($comments) {
        return \model\CommentModel::renderListHtml($comments);
    }

    /**
     * 预渲染评论表单 HTML
     */
    private function renderCommentForm($articleId, $captchaEnabled) {
        $html = '<form method="post" action="' . article_url($articleId) . '" class="comment-form">';
        $html .= '<input type="hidden" name="action" value="comment">';

        // 已登录会员时自动填入用户名和邮箱并设为 readonly
        $loggedIn = member_is_logged_in();
        if ($loggedIn) {
            $member = member_current();
            $authorVal = e($member['display_name'] ?: $member['username']);
            $emailVal  = e($member['email'] ?? '');
            $html .= '<div class="form-row">';
            $html .= '<input type="text" name="author" value="' . $authorVal . '" placeholder="您的昵称 *" required maxlength="50" class="input-half" readonly>';
            $html .= '<input type="email" name="email" value="' . $emailVal . '" placeholder="邮箱（选填）" maxlength="100" class="input-half" readonly>';
            $html .= '</div>';
        } else {
            $html .= '<div class="form-row">';
            $html .= '<input type="text" name="author" placeholder="您的昵称 *" required maxlength="50" class="input-half">';
            $html .= '<input type="email" name="email" placeholder="邮箱（选填）" maxlength="100" class="input-half">';
            $html .= '</div>';
        }
        $html .= '<textarea name="content" placeholder="说点什么吧... *" required maxlength="1000" rows="3" class="input-textarea"></textarea>';
        if ($captchaEnabled) {
            $html .= '<div class="captcha-row">';
            $html .= '<input type="text" name="captcha" placeholder="验证码 *" required maxlength="4" autocomplete="off" class="captcha-input">';
            $html .= '<img src="/captcha.php?name=comment&t=' . time() . '" alt="验证码" title="点击刷新" class="captcha-img" onclick="this.src=\'/captcha.php?name=comment&t=\'+Date.now()">';
            $html .= '</div>';
        }
        $html .= '<button type="submit" class="btn-submit">发表评论</button>';
        $html .= '</form>';
        return $html;
    }

    /**
     * 处理评论提交（多态：target=article|model）
     *
     * @param int    $targetId 目标 ID（article_id 列承载通用目标 ID）
     * @param string $target   目标类型（article / model）
     * @return string|true 错误信息或 true 表示成功
     */
    private function handleComment($targetId, $target = 'article', $modelKey = '') {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $target   = ($target === '') ? 'article' : (string)$target;
        $targetId = (int)$targetId;

        // 目标模型标识：仅模型目标写入，非法值与其它目标一律空串
        // （早于本列的历史行无法解析，不按记录 ID 猜测模型）
        $modelKey = strtolower(trim((string)$modelKey));
        if ($target !== 'model' || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $modelKey)) {
            $modelKey = '';
        }

        $author  = input('author', '', 'post');
        $email   = input('email', '', 'post');
        $content = input('content', '', 'post');

        if (empty($author) || empty($content)) {
            return '昵称和评论内容不能为空';
        }

        // 验证码校验
        if (Captcha::isEnabled('comment')) {
            $captchaInput = input('captcha', '', 'post');
            if (!Captcha::verify($captchaInput, 'comment')) {
                return '验证码错误或已过期';
            }
        }

        // L3 修复：同 IP 当日评论限次，防止脚本批量刷评论
        if ($this->model('Comment')->todayCountByIp(get_client_ip()) >= 10) {
            return '今日评论数已达上限，请明天再试';
        }

        // 检查评论权限（已登录会员）
        if (member_is_logged_in() && !member_has_permission('comment')) {
            return '您的账号暂无评论权限，请联系管理员。';
        }

        // XSS 防护 + 模板标签防注入
        $author = mb_substr(strip_tags(strip_template_tags($author)), 0, 50);
        $email = mb_substr(strip_tags(strip_template_tags($email)), 0, 100);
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
        $author  = filter_sensitive_words($author,  'comment', $filterUser);
        $content = filter_sensitive_words($content, 'comment', $filterUser);

        $commentModel = $this->model('Comment');
        $newId = $commentModel->addComment([
            'article_id'  => $targetId,
            'target_type' => $target,
            'target_key'  => $modelKey,
            'author'     => $author,
            'email'      => $email,
            'content'    => $content,
            'ip'         => get_client_ip(),
            'member_id'  => $memberId,
        ]);

        // Hook：评论提交成功
        hook('comment.after_add', $newId, $targetId, [
            'target_type' => $target,
            'target_key'  => $modelKey,
            'author'     => $author,
            'email'      => $email,
            'content'    => $content,
            'ip'         => get_client_ip(),
            'member_id'  => $memberId,
        ]);

        // 新评论通知管理员（后台开启且已配置管理员邮箱时发送）
        $adminEmail = site_config('notify_admin_email', '');
        if (site_config('notify_new_comment', '0') === '1' && !empty($adminEmail)) {
            $articleTitle = '';
            if ($target === 'model') {
                // 自定义模型内容：取模型记录标题作为通知上下文
                try {
                    $name = strtolower(trim((string)input('name', '', 'post')));
                    $mTable = DynamicModel::of($name)->fullTable();
                    $artInfo = $this->db->fetch("SELECT * FROM {$mTable} WHERE id = ?", [$targetId]);
                    if (is_array($artInfo)) {
                        $articleTitle = (string)($artInfo['title'] ?? ($artInfo['name'] ?? ''));
                    }
                } catch (\Throwable $e) {
                    $articleTitle = '';
                }
            } else {
                $artModel = $this->model('Article');
                $artInfo = $artModel->findById($targetId);
                if ($artInfo) {
                    $articleTitle = $artInfo['title'];
                }
            }
            // 多邮箱解析：支持逗号、分号、换行分隔
            $emails = array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $adminEmail)));
            foreach ($emails as $email) {
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    \qbcms\Core\Mailer::sendTemplate('new_comment', $email, [
                        '{author}'        => $author,
                        '{time}'          => date('Y-m-d H:i:s'),
                        '{content}'       => $content,
                        '{article_title}' => $articleTitle,
                        '{manage_url}'    => admin_url('Comment'),
                    ]);
                }
            }
        }

        // 新评论短信提醒管理员（开关、管理员手机号均由 Sms 内部判断，未开启时静默跳过）
        \qbcms\Core\Sms::notifyAdmin(
            '新评论：' . mb_substr($author, 0, 12) . ' — ' . mb_substr(preg_replace('/\s+/u', ' ', $content), 0, 40),
            'sms_admin_comment'
        );

        return true;
    }

    /**
     * 评论提交 API（AJAX JSON，多态）
     *
     * POST 参数：id=目标ID, target=article|model（model 另带 name=模型标识）,
     *            author、email、content、captcha（启用验证码时）
     *
     * 说明：与文章页表单提交共用同一校验管线（验证码 / 敏感词 / 审核开关），
     *       静态页评论区通过本接口提交，避免向静态 .html 文件 POST。
     */
    public function comment() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '请求方式不正确'], 405);
        }

        $targetId = (int)input('id', 0, 'post');
        $target   = strtolower(trim((string)input('target', 'article', 'post')));

        if ($targetId <= 0) {
            $this->json(['success' => false, 'message' => '参数错误']);
        }
        if ($target === '') {
            $target = 'article';
        }
        if (!in_array($target, ['article', 'model'], true)) {
            $this->json(['success' => false, 'message' => '不支持的类型']);
        }

        if ($target === 'model') {
            $name = strtolower(trim((string)input('name', '', 'post')));
            if ($name === '') {
                $this->json(['success' => false, 'message' => '参数错误']);
            }
            try {
                $model = DynamicModel::of($name);
            } catch (\Throwable $e) {
                $this->json(['success' => false, 'message' => '模型不存在']);
            }
            $table = $model->fullTable();
            $row   = $this->db->fetch("SELECT * FROM {$table} WHERE id = ?", [$targetId]);
            if (!$row || (isset($row['status']) && (int)$row['status'] !== 1)) {
                $this->json(['success' => false, 'message' => '内容不存在或已下架']);
            }

            // ===== 评论门控（模型能力：允许评论 + 主体维度）=====
            // 位置固定在模型校验通过之后、handleComment() 调用之前：
            // handleComment() 内的会员权限校验只对已登录会员生效，游客走匿名分支不经过该处，
            // 若把拦截写进会员分支会漏拦游客；放在这里对会员与游客统一生效。
            // 作用范围限定 target=model；target=article 由既有全局设置控制，不在本块范围。
            $capOptions = $model->options();
            if (!ContentCapabilities::enabled($capOptions, 'feature_comment')) {
                $this->json(['success' => false, 'message' => '该内容已关闭评论']);
            }
            if (!ContentCapabilities::audienceAllows($capOptions, 'feature_comment')) {
                $this->json([
                    'success'  => false,
                    'message'  => ContentCapabilities::audienceDenyMessage($capOptions, 'feature_comment'),
                    'need_login' => !member_is_logged_in(),
                ]);
            }
        } else {
            $articleModel = $this->model('Article');
            $article = $articleModel->findById($targetId);
            if (!$article || $article['status'] != 1) {
                $this->json(['success' => false, 'message' => '文章不存在或已下架']);
            }
        }

        $result = $this->handleComment($targetId, $target, $target === 'model' ? $name : '');
        if ($result === true) {
            $audit = site_config('comment_audit', '0');
            $msg = ($audit === '1' || $audit === 1) ? '评论已提交，审核通过后显示' : '评论发表成功！';
            $this->json(['success' => true, 'message' => $msg]);
        }
        $this->json(['success' => false, 'message' => $result]);
    }

    /**
     * 点赞 API（AJAX JSON）
     * 游客：按 IP 每天限 1 次点赞（不可取消）
     * 会员：可点赞/取消点赞/重新点赞，不受时间限制
     *
     * POST 参数：id=目标ID, action=like|unlike, target=article|model（model 另带 name=模型标识）
     */
    public function like() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '请求方式不正确'], 405);
        }

        $articleId = (int)input('id', 0, 'post');
        $action    = input('action', 'like', 'post');
        $target    = strtolower(trim((string)input('target', 'article', 'post')));

        if ($articleId <= 0) {
            $this->json(['success' => false, 'message' => '参数错误']);
        }

        // target 缺省 article，保持既有调用零回归；model 需另带 name=模型标识
        if ($target === '') {
            $target = 'article';
        }
        if (!in_array($target, ['article', 'model'], true)) {
            $this->json(['success' => false, 'message' => '不支持的类型']);
        }
        if ($target === 'model') {
            $name = strtolower(trim((string)input('name', '', 'post')));
            if ($name === '') {
                $this->json(['success' => false, 'message' => '参数错误']);
            }
            try {
                $model = DynamicModel::of($name);
            } catch (\Throwable $e) {
                $this->json(['success' => false, 'message' => '模型不存在']);
            }
            $table = $model->fullTable();
            $row   = $this->db->fetch("SELECT * FROM {$table} WHERE id = ?", [$articleId]);
            if (!$row || (isset($row['status']) && (int)$row['status'] !== 1)) {
                $this->json(['success' => false, 'message' => '内容不存在或已下架']);
            }
        } else {
            // 验证文章存在且已发布
            $articleModel = $this->model('Article');
            $article = $articleModel->findById($articleId);
            if (!$article || $article['status'] != 1) {
                $this->json(['success' => false, 'message' => '文章不存在或已下架']);
            }
        }

        $likeModel = $this->model('ArticleLike');
        $ip = get_client_ip();
        $memberId = 0;
        $isMember = false;

        if (member_is_logged_in()) {
            $member = member_current();
            $memberId = (int)$member['id'];
            $isMember = true;
        }

        // 游客不能取消点赞
        if (!$isMember && $action === 'unlike') {
            $this->json(['success' => false, 'message' => '游客不能取消点赞']);
        }

        // 目标模型标识：仅模型目标写入（文章目标为空串，与既有记录口径一致）
        $modelKey = ($target === 'model') ? $name : '';

        if ($isMember && $action === 'unlike') {
            $result = $likeModel->unlike($articleId, $memberId, $target, $modelKey);
        } else {
            $result = $likeModel->like($articleId, $memberId, $ip, $isMember, $target, $modelKey);
        }

        $result['count'] = $likeModel->getLikeCount($articleId, $target, $modelKey);
        $this->json($result);
    }

    /**
     * 收藏 API（AJAX JSON）
     * 仅会员可用，受 RBAC 权限控制
     * 未登录 -> code=401 提示登录
     * 已登录但无权限 -> code=403 提示无权限
     *
     * POST 参数：id=目标ID, action=favorite|unfavorite, target=article|model（model 另带 name=模型标识）
     */
    public function favorite() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '请求方式不正确'], 405);
        }

        $articleId = (int)input('id', 0, 'post');
        $action    = input('action', 'favorite', 'post');
        $target    = strtolower(trim((string)input('target', 'article', 'post')));

        if ($articleId <= 0) {
            $this->json(['success' => false, 'message' => '参数错误']);
        }

        // target 缺省 article，保持既有调用零回归；model 需另带 name=模型标识
        if ($target === '') {
            $target = 'article';
        }
        if (!in_array($target, ['article', 'model'], true)) {
            $this->json(['success' => false, 'message' => '不支持的类型']);
        }
        if ($target === 'model') {
            $name = strtolower(trim((string)input('name', '', 'post')));
            if ($name === '') {
                $this->json(['success' => false, 'message' => '参数错误']);
            }
            try {
                $model = DynamicModel::of($name);
            } catch (\Throwable $e) {
                $this->json(['success' => false, 'message' => '模型不存在']);
            }
            $table = $model->fullTable();
            $row   = $this->db->fetch("SELECT * FROM {$table} WHERE id = ?", [$articleId]);
            if (!$row || (isset($row['status']) && (int)$row['status'] !== 1)) {
                $this->json(['success' => false, 'message' => '内容不存在或已下架']);
            }
        } else {
            // 验证文章存在且已发布
            $articleModel = $this->model('Article');
            $article = $articleModel->findById($articleId);
            if (!$article || $article['status'] != 1) {
                $this->json(['success' => false, 'message' => '文章不存在或已下架']);
            }
        }

        // 未登录 -> 提示需要登录
        if (!member_is_logged_in()) {
            $loginUrl = member_url('login', ['redirect' => urlencode(article_url($articleId))]);
            $this->json([
                'success'   => false,
                'code'      => 401,
                'message'   => '请先登录后再收藏文章',
                'login_url' => $loginUrl,
            ]);
        }

        $member = member_current();
        $memberId = (int)$member['id'];

        // RBAC 权限检查
        if (!member_has_permission('favorite')) {
            $roleName = $member['role_name'] ?? '当前用户组';
            $this->json([
                'success'   => false,
                'code'      => 403,
                'message'   => '您所在的用户组（' . $roleName . '）没有收藏权限',
                'role_name' => $roleName,
            ]);
        }

        $favModel = $this->model('ArticleFavorite');

        // 目标模型标识：仅模型目标写入（文章目标为空串，与既有记录口径一致）
        $modelKey = ($target === 'model') ? $name : '';

        if ($action === 'unfavorite') {
            $result = $favModel->unfavorite($articleId, $memberId, $target, $modelKey);
        } else {
            $result = $favModel->favorite($articleId, $memberId, $target, $modelKey);
        }

        $result['count'] = $favModel->getFavoriteCount($articleId, $target, $modelKey);
        $this->json($result);
    }
}
