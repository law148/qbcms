<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 评论管理控制器
 * 列表查看、审核、回复、删除
 */
class CommentController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 评论列表（分页）
     */
    public function index() {
        $commentModel = $this->model('Comment');

        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('comment'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('comment');
        }

        // 状态筛选：-1=全部, 0=待审核, 1=已通过
        $status = (int)input('status', -1, 'get');

        $result = $commentModel->getAdminList($page, $pageSize, $status);

        // 评论目标归属：可能是文章，也可能是自定义模型内容。标题与所属模型统一由
        // InteractionTarget 解析（不按记录 ID 猜模型；历史行缺少模型标识时按「不可归属」呈现）。
        $modelTitles = $this->modelTitleMap();
        $list = $result['list'];
        foreach ($list as $i => $row) {
            $target = \qbcms\Core\InteractionTarget::resolveRow($row);
            $list[$i]['target'] = $target;
            $list[$i]['target_model_label'] = $this->targetModelLabel($target, $modelTitles);
            $list[$i]['target_model_url'] = $this->targetModelUrl($target, $modelTitles);
        }

        $this->adminDisplay('comment_index', [
            'list'       => $list,
            'total'      => $result['total'],
            'totalPages' => $result['totalPages'],
            'page'       => $result['page'],
            'pageSize'   => $result['pageSize'],
            'status'     => $status,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 内容模型标识 → 中文显示名
     * @return array ['product' => '产品', ...]
     */
    private function modelTitleMap() {
        $out = [];
        try {
            foreach (\qbcms\Core\ModelRegistry::instance()->all(true) as $name => $def) {
                $name = (string)$name;
                if ($name === '') {
                    continue;
                }
                $title = (isset($def['title']) && $def['title'] !== '') ? (string)$def['title'] : $name;
                $out[$name] = $title;
            }
        } catch (\Throwable $e) {
            $out = [];
        }
        return $out;
    }

    /**
     * 评论目标所属内容模型的展示文案
     *
     * @param array $target      InteractionTarget 的解析结果
     * @param array $modelTitles 模型标识 → 显示名
     * @return string
     */
    private function targetModelLabel(array $target, array $modelTitles) {
        $type = isset($target['type']) ? (string)$target['type'] : 'article';
        if ($type === 'article') {
            return '文章';
        }
        if ($type === 'topic') {
            return '专题';
        }
        if ($type === 'guestbook') {
            return '留言板';
        }
        // 相册插件互动目标（图片评论复用系统评论表）
        if ($type === 'album_photo') {
            return '相册图片';
        }
        if ($type === 'album') {
            return '相册';
        }
        if ($type === 'model') {
            $key = isset($target['key']) ? (string)$target['key'] : '';
            // 两种情况统一按「不可归属」：引入模型标识之前的历史评论（无标识）、
            // 以及标识已对应不到现有模型的评论。均不按记录 ID 反推。
            if ($key === '' || !isset($modelTitles[$key])) {
                return '不可归属';
            }
            return $modelTitles[$key];
        }
        return '—';
    }

    /**
     * 评论目标所属模型在后台的入口地址（可点击查看该模型的内容）
     *
     * 自定义模型进入该模型的内容管理页；文章进入文章管理页。
     * 无法归属（缺少模型标识或标识已对应不到现有模型）与专题 / 留言板不提供链接。
     *
     * @param array $target      InteractionTarget 的解析结果
     * @param array $modelTitles 模型标识 → 显示名（用于判断标识是否仍可用）
     * @return string 空串表示不提供链接
     */
    private function targetModelUrl(array $target, array $modelTitles) {
        $type = isset($target['type']) ? (string)$target['type'] : 'article';
        if ($type === 'article') {
            return admin_url('Article', 'index');
        }
        if ($type === 'model') {
            $key = isset($target['key']) ? (string)$target['key'] : '';
            if ($key === '' || !isset($modelTitles[$key])) {
                return '';
            }
            return admin_url('ContentModel', 'content', ['name' => $key]);
        }
        return '';
    }

    /**
     * 批量删除评论
     */
    public function batchDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Comment'));
        }

        $idsStr = input('ids', '', 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Comment') . '&error=' . urlencode('未选择任何评论'));
        }

        $commentModel = $this->model('Comment');
        $recycleModel = $this->model('Recycle');
        $admin = $this->getAdmin();
        $count = 0;

        foreach ($ids as $id) {
            $comment = $commentModel->findById($id);
            if ($comment) {
                $recycleModel->recycle('comment', $comment, $admin['id'], $admin['username']);
                $commentModel->deleteById($id);
                Log::record('comment', 'delete', $id, mb_substr($comment['content'] ?? '', 0, 50));
                $count++;
            }
        }

        redirect(admin_url('Comment') . '&deleted=' . $count);
    }

    /**
     * 批量修改评论状态
     */
    public function batchStatus() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Comment'));
        }

        $idsStr = input('ids', '', 'post');
        $status = (int)input('status', 1, 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Comment') . '&error=' . urlencode('未选择任何评论'));
        }

        $commentModel = $this->model('Comment');
        foreach ($ids as $id) {
            $commentModel->updateById($id, ['status' => $status]);
            Log::record('comment', 'audit', $id, '状态改为 ' . $status);
        }

        redirect(admin_url('Comment') . ($status == 1 ? '&approved=' : '&unapproved=') . count($ids));
    }

    /**
     * 审核通过
     */
    public function approve() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Comment'));
        }
        // 修复：行内表单的 id 位于 action 查询串中（POST body 仅含 _token），
        // 必须从 GET 读取；为兼容把 id 放进 body 的调用方，GET 缺失时回退 POST。
        $id = $this->resolveCommentId();
        if ($id <= 0) {
            redirect(admin_url('Comment'));
        }

        $commentModel = $this->model('Comment');
        $comment = $commentModel->findById($id);
        if (empty($comment)) {
            redirect(admin_url('Comment') . '&error=' . urlencode('评论不存在或已被删除'));
        }

        $commentModel->updateById($id, ['status' => 1]);
        Log::record('comment', 'audit', $id, '审核通过');

        $this->refreshCommentTarget($comment);

        redirect(admin_url('Comment') . '&approved=1');
    }

    /**
     * 取消审核（隐藏）
     */
    public function unapprove() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Comment'));
        }
        // 修复：同 approve()，id 从 action 查询串（GET）读取。
        $id = $this->resolveCommentId();
        if ($id <= 0) {
            redirect(admin_url('Comment'));
        }

        $commentModel = $this->model('Comment');
        $comment = $commentModel->findById($id);
        if (empty($comment)) {
            redirect(admin_url('Comment') . '&error=' . urlencode('评论不存在或已被删除'));
        }

        $commentModel->updateById($id, ['status' => 0]);
        Log::record('comment', 'audit', $id, '取消审核');

        $this->refreshCommentTarget($comment);

        redirect(admin_url('Comment') . '&unapproved=1');
    }

    /**
     * 管理员回复评论
     */
    public function reply() {
        $id = $this->resolveCommentId();
        if ($id <= 0) {
            redirect(admin_url('Comment'));
        }

        $reply = input('reply', '', 'post');
        $safeReply = mb_substr(clean_html($reply), 0, 2000);
        if (empty($safeReply)) {
            redirect(admin_url('Comment') . '&error=' . urlencode('回复内容不能为空'));
        }

        $commentModel = $this->model('Comment');
        $comment = $commentModel->findById($id);
        if (empty($comment)) {
            redirect(admin_url('Comment') . '&error=' . urlencode('评论不存在或已被删除'));
        }

        $admin = $this->getAdmin();

        // reply_time 语义为「首次回复时间」，作为回复时效的判定基准：仅首次回复时写入，此后修改不再改动；
        // 「最后修改时间」由 reply_update_time 单独记录，每次保存都刷新，两者互不覆盖。
        $now = time();
        $data = [
            'reply'             => $safeReply,
            'reply_update_time' => $now,
            'reply_admin'       => isset($admin['username']) && $admin['username'] !== '' ? $admin['username'] : '管理员',
        ];
        if (empty($comment['reply_time'])) {
            $data['reply_time'] = $now;
        }

        $commentModel->updateById($id, $data);
        Log::record('comment', 'edit', $id, '回复评论');

        $this->refreshCommentTarget($comment);

        redirect(admin_url('Comment') . '&replied=1');
    }

    /**
     * 删除评论（先存入回收站再删除）
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Comment'));
        }
        // 删除链接由后台全局 JS（layout.php）转换为 POST 表单，并把查询串参数（含 id）写入 body，故此处读 POST。
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('Comment'));
        }

        $commentModel = $this->model('Comment');

        // 先保存到回收站
        $comment = $commentModel->findById($id);
        if ($comment) {
            $recycleModel = $this->model('Recycle');
            $admin = $this->getAdmin();
            $recycleModel->recycle('comment', $comment, $admin['id'], $admin['username']);
        }

        $commentModel->deleteById($id);
        Log::record('comment', 'delete', $id, mb_substr($comment['content'] ?? '', 0, 50));
        redirect(admin_url('Comment') . '&deleted=1');
    }

    /**
     * 解析评论 ID
     *
     * 行内操作表单的 id 位于 action 查询串中，POST body 仅含 CSRF 令牌；
     * 因此优先从 GET 读取，GET 缺失时回退 POST（兼容全局 JS 转换的删除式 POST）。
     *
     * @return int
     */
    private function resolveCommentId() {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'post');
        }
        return $id;
    }

    /**
     * 评论状态/回复变更后刷新受影响的产物与缓存
     *
     * 说明：StaticHtml::trigger() 内部会先无条件清理页面缓存域，因此即便站点未开启静态化，
     * 页面输出缓存也会失效；这里再按目标类型补一次静态页刷新，避免修复后前台仍显示旧状态。
     *
     * @param array $comment 变更前的评论行（含 article_id / target_type）
     * @return void
     */
    private function refreshCommentTarget($comment) {
        $targetId = isset($comment['article_id']) ? (int)$comment['article_id'] : 0;
        $targetType = isset($comment['target_type']) && $comment['target_type'] !== '' ? (string)$comment['target_type'] : 'article';

        try {
            if ($targetType === 'article' && $targetId > 0) {
                \qbcms\Core\StaticHtml::trigger('article', $targetId, 'publish');
            } else {
                Controller::clearCacheDomains(['page']);
            }
        } catch (\Throwable $e) {
            // 刷新失败不阻断主流程（状态/回复已入库）
        }

        $this->clearTplCache();
    }
}