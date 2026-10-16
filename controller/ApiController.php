<?php
namespace controller;

use qbcms\Core\Controller;

/**
 * 动态数据 API 控制器
 * 供静态 HTML 页面通过 AJAX 调用，注入实时数据
 *
 * 接口清单：
 *   articleContent → 文章正文（含会员权限校验）
 *   hit            → 浏览量（自增后返回）
 *   comments       → 评论列表
 *   counts         → 点赞/收藏数 + 当前用户状态
 */
class ApiController extends Controller
{
    /**
     * 获取文章正文（含会员权限校验）
     * GET: /index.php?c=Api&a=articleContent&id=123
     */
    public function articleContent()
    {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            return $this->json(['error' => '参数错误'], 400);
        }

        $articleModel = $this->model('Article');
        $article = $articleModel->findById($id);

        if (!$article || $article['status'] != 1) {
            return $this->json(['error' => '文章不存在'], 404);
        }

        // 会员权限校验（B5：统一走 member_is_logged_in()，禁用的会员立即失效）
        if (!empty($article['member_only'])) {
            if (!member_is_logged_in()) {
                return $this->json([
                    'error'       => '需要登录',
                    'need_login'  => true,
                    'preview'     => $article['description'] ?? ''
                ], 403);
            }
        }

        // 增加浏览量（静态生成时不计入）
        if (empty($_GET['_static_generate'])) {
            $articleModel->incrementHits($id);
            $article['hits']++;
        }

        return $this->json([
            'id'          => $id,
            'content'     => $article['content'],
            'hits'        => (int)$article['hits'],
            'member_only' => (int)$article['member_only'],
        ]);
    }

    /**
     * 获取浏览量（并自增）
     * GET: /index.php?c=Api&a=hit&id=123
     */
    public function hit()
    {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            return $this->json(['error' => '参数错误'], 400);
        }

        $articleModel = $this->model('Article');
        $article = $articleModel->findById($id);

        if (!$article || $article['status'] != 1) {
            return $this->json(['error' => '文章不存在'], 404);
        }

        $articleModel->incrementHits($id);

        return $this->json([
            'id'   => $id,
            'hits' => (int)$article['hits'] + 1,
        ]);
    }

    /**
     * 批量获取文章浏览量（只读，不递增）
     * GET: /index.php?c=Api&a=hitsBatch&ids=1,2,3
     */
    public function hitsBatch()
    {
        $idsRaw = input('ids', '', 'get');
        $ids = array_values(array_filter(array_map('intval', explode(',', $idsRaw))));
        if (empty($ids)) {
            return $this->json(['error' => '参数错误'], 400);
        }
        $ids = array_slice($ids, 0, 100);

        $articleModel = $this->model('Article');
        $items = $articleModel->getHitsBatch($ids);

        return $this->json([
            'items' => $items,
        ]);
    }

    /**
     * 获取文章评论列表
     * GET: /index.php?c=Api&a=comments&id=123&page=1
     */
    public function comments()
    {
        $id = (int)input('id', 0, 'get');
        $page = max(1, (int)input('page', 1, 'get'));
        $pageSize = max(1, min(50, (int)input('pageSize', 10, 'get')));

        if ($id <= 0) {
            return $this->json(['error' => '参数错误'], 400);
        }

        $commentModel = $this->model('Comment');
        $list = $commentModel->getByArticle($id, $pageSize);
        $html = \model\CommentModel::renderListHtml($list);

        return $this->json([
            'id'       => $id,
            'page'     => $page,
            'pageSize' => $pageSize,
            'list'     => $list,
            'html'     => $html,
        ]);
    }

    /**
     * 获取文章点赞/收藏数及当前用户状态
     * GET: /index.php?c=Api&a=counts&id=123
     */
    public function counts()
    {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            return $this->json(['error' => '参数错误'], 400);
        }

        $likeModel = $this->model('ArticleLike');
        $favModel  = $this->model('ArticleFavorite');

        $likes      = $likeModel->getLikeCount($id);
        $favorites  = $favModel->getFavoriteCount($id);

        // 当前用户状态（B5：禁用会员实时失效，不返回其点赞/收藏状态）
        $memberId      = member_is_logged_in() ? (int)$_SESSION['member_id'] : 0;
        $isLiked       = false;
        $isFavorited   = false;

        if ($memberId > 0) {
            $isLiked     = $likeModel->isLiked($id, $memberId);
            $isFavorited = $favModel->isFavorited($id, $memberId);
        }

        return $this->json([
            'id'           => $id,
            'likes'        => (int)$likes,
            'favorites'    => (int)$favorites,
            'isLiked'      => (bool)$isLiked,
            'isFavorited'  => (bool)$isFavorited,
        ]);
    }
}
