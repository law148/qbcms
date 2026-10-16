<?php
namespace controller;

use qbcms\Core\Controller;
use qbcms\Core\Captcha;

/**
 * 前台文章页控制器
 * URL: /article-1.html 或 index.php?c=Article&a=index&id=1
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
        // member_only=1 且未登录时，物理截断 content 字段，
        // 确保正文不出现在 HTML 源码中；模板层据标志显示登录提示，
        // JS 端另有 Api::articleContent 做二次权限校验（动态注入）。
        $memberRestricted = false;
        if (!empty($article['member_only']) && !member_is_logged_in()) {
            $memberRestricted = true;
            $article['content'] = '';
        }

        // ===== 静态生成模式下会员文章正文留空 =====
        // 模板引擎仅支持简单布尔变量，此处预计算组合标志：
        // 静态生成（StaticHtml 注入 _static_generate）且文章为会员专属时，
        // 骨架 HTML 不含正文，由前端 JS 调用 Api::articleContent 动态注入。
        $isStaticGen    = !empty($_GET['_static_generate']);
        $isMemberArticle = !empty($article['member_only']);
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
     * 处理评论提交
     * @return string|true 错误信息或 true 表示成功
     */
    private function handleComment($articleId) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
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
            'article_id' => $articleId,
            'author'     => $author,
            'email'      => $email,
            'content'    => $content,
            'ip'         => get_client_ip(),
            'member_id'  => $memberId,
        ]);

        // Hook：评论提交成功
        hook('comment.after_add', $newId, $articleId, [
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
            $artModel = $this->model('Article');
            $artInfo = $artModel->findById($articleId);
            if ($artInfo) {
                $articleTitle = $artInfo['title'];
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

        return true;
    }

    /**
     * 点赞 API（AJAX JSON）
     * 游客：按 IP 每天限 1 次点赞（不可取消）
     * 会员：可点赞/取消点赞/重新点赞，不受时间限制
     *
     * POST 参数：id=文章ID, action=like|unlike
     */
    public function like() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '请求方式不正确'], 405);
        }

        $articleId = (int)input('id', 0, 'post');
        $action    = input('action', 'like', 'post');

        if ($articleId <= 0) {
            $this->json(['success' => false, 'message' => '参数错误']);
        }

        // 验证文章存在且已发布
        $articleModel = $this->model('Article');
        $article = $articleModel->findById($articleId);
        if (!$article || $article['status'] != 1) {
            $this->json(['success' => false, 'message' => '文章不存在或已下架']);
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

        if ($isMember && $action === 'unlike') {
            $result = $likeModel->unlike($articleId, $memberId);
        } else {
            $result = $likeModel->like($articleId, $memberId, $ip, $isMember);
        }

        $result['count'] = $likeModel->getLikeCount($articleId);
        $this->json($result);
    }

    /**
     * 收藏 API（AJAX JSON）
     * 仅会员可用，受 RBAC 权限控制
     * 未登录 -> code=401 提示登录
     * 已登录但无权限 -> code=403 提示无权限
     *
     * POST 参数：id=文章ID, action=favorite|unfavorite
     */
    public function favorite() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '请求方式不正确'], 405);
        }

        $articleId = (int)input('id', 0, 'post');
        $action    = input('action', 'favorite', 'post');

        if ($articleId <= 0) {
            $this->json(['success' => false, 'message' => '参数错误']);
        }

        // 验证文章存在且已发布
        $articleModel = $this->model('Article');
        $article = $articleModel->findById($articleId);
        if (!$article || $article['status'] != 1) {
            $this->json(['success' => false, 'message' => '文章不存在或已下架']);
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

        if ($action === 'unfavorite') {
            $result = $favModel->unfavorite($articleId, $memberId);
        } else {
            $result = $favModel->favorite($articleId, $memberId);
        }

        $result['count'] = $favModel->getFavoriteCount($articleId);
        $this->json($result);
    }
}
