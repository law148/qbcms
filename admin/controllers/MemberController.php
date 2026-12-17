<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;
use model\MemberRoleModel;

/**
 * 会员管理控制器
 * 列表/添加/编辑/删除会员，设置投稿栏目权限
 */
class MemberController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 会员列表（分页）
     */
    public function index() {
        $memberModel = $this->model('Member');

        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('member'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('member');
        }

        $result = $memberModel->getAdminList($page, $pageSize);

        // 为每个会员获取栏目权限数量
        foreach ($result['list'] as &$row) {
            $row['category_count'] = count($memberModel->getOwnCategories($row['id']));
        }

        $this->adminDisplay('member_index', [
            'list'       => $result['list'],
            'total'      => $result['total'],
            'totalPages' => $result['totalPages'],
            'page'       => $result['page'],
            'pageSize'   => $result['pageSize'],
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 添加会员
     */
    public function create() {
        $catModel = $this->model('Category');
        // 投稿栏目权限只对文章模型栏目开放（会员端仅能向文章类栏目投稿）
        $categories = $this->postableCategories($catModel);

        $roleModel = new MemberRoleModel();
        $roles = $roleModel->getAllRoles();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $memberModel = $this->model('Member');
            $result = $memberModel->adminCreate([
                'username'     => input('username', '', 'post'),
                'password'     => input('password', '', 'post'),
                'email'        => input('email', '', 'post'),
                'phone'        => input('phone', '', 'post'),
                'display_name' => input('display_name', '', 'post'),
                'status'       => input('status', 1, 'post'),
                'gender'       => input('gender', 0, 'post'),
                'address'      => input('address', '', 'post'),
                'qq'           => input('qq', '', 'post'),
                'wechat'       => input('wechat', '', 'post'),
                'role_id'      => input('role_id', 0, 'post'),
            ]);

            if ($result['success']) {
                // 设置栏目权限（只落文章类栏目，非文章栏目的勾选一律忽略）
                $categoryIds = input('categories', [], 'post');
                if (!is_array($categoryIds)) $categoryIds = [];
                $categoryIds = $this->filterPostableCategoryIds($catModel, $categoryIds);
                $memberModel->setCategories($result['id'], $categoryIds);
                Log::record('member', 'add', $result['id'], input('username', '', 'post'));
                redirect(admin_url('Member') . '&created=1');
            } else {
                $this->adminDisplay('member_form', [
                    'categories'  => $categories,
                    'roles'       => $roles,
                    'selectedCats' => input('categories', [], 'post'),
                    'error'       => $result['message'],
                    'admin'       => $this->getAdmin(),
                    'isEdit'      => false,
                    'formData'    => [
                        'username'     => input('username', '', 'post'),
                        'email'        => input('email', '', 'post'),
                        'phone'        => input('phone', '', 'post'),
                        'display_name' => input('display_name', '', 'post'),
                        'status'       => input('status', 1, 'post'),
                        'gender'       => input('gender', 0, 'post'),
                        'address'      => input('address', '', 'post'),
                        'qq'           => input('qq', '', 'post'),
                        'wechat'       => input('wechat', '', 'post'),
                        'role_id'      => input('role_id', 0, 'post'),
                    ],
                ]);
                return;
            }
        }

        $this->adminDisplay('member_form', [
            'categories'  => $categories,
            'roles'       => $roles,
            'selectedCats' => [],
            'error'       => '',
            'admin'       => $this->getAdmin(),
            'isEdit'      => false,
            'formData'    => [],
        ]);
    }

    /**
     * 编辑会员
     */
    public function edit() {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Member') . '&error=' . urlencode('无效的会员ID'));
        }

        $memberModel = $this->model('Member');
        $member = $memberModel->findById($id);

        if (!$member) {
            redirect(admin_url('Member') . '&error=' . urlencode('会员不存在'));
        }

        // 不传密码到视图
        unset($member['password']);

        $catModel = $this->model('Category');
        // 投稿栏目权限只对文章模型栏目开放（会员端仅能向文章类栏目投稿）
        $categories = $this->postableCategories($catModel);

        $roleModel = new MemberRoleModel();
        $roles = $roleModel->getAllRoles();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $avatar = $member['avatar'] ?? '';

            // 处理头像上传
            if (!empty($_FILES['avatar']['tmp_name']) && $_FILES['avatar']['error'] === UPLOAD_ERR_OK) {
                $uploadResult = $this->uploadAvatar($_FILES['avatar'], $avatar, $id);
                if (is_array($uploadResult)) {
                    $this->adminDisplay('member_form', [
                        'categories'  => $categories,
                        'roles'       => $roles,
                        'selectedCats' => input('categories', [], 'post'),
                        'error'       => $uploadResult['error'],
                        'admin'       => $this->getAdmin(),
                        'isEdit'      => true,
                        'member'      => $member,
                        'formData'    => [
                            'email'        => input('email', '', 'post'),
                            'phone'        => input('phone', '', 'post'),
                            'display_name' => input('display_name', '', 'post'),
                            'status'       => input('status', 1, 'post'),
                            'gender'       => input('gender', 0, 'post'),
                            'address'      => input('address', '', 'post'),
                            'qq'           => input('qq', '', 'post'),
                            'wechat'       => input('wechat', '', 'post'),
                            'role_id'      => input('role_id', 0, 'post'),
                        ],
                    ]);
                    return;
                }
                $avatar = $uploadResult;
            }

            $result = $memberModel->adminUpdate($id, [
                'email'        => input('email', '', 'post'),
                'phone'        => input('phone', '', 'post'),
                'display_name' => input('display_name', '', 'post'),
                'status'       => input('status', 1, 'post'),
                'password'     => input('password', '', 'post'),
                'gender'       => input('gender', 0, 'post'),
                'address'      => input('address', '', 'post'),
                'qq'           => input('qq', '', 'post'),
                'wechat'       => input('wechat', '', 'post'),
                'avatar'       => $avatar,
                'role_id'      => input('role_id', 0, 'post'),
            ]);

            if ($result['success']) {
                // 更新栏目权限（只落文章类栏目，非文章栏目的勾选一律忽略）
                $categoryIds = input('categories', [], 'post');
                if (!is_array($categoryIds)) $categoryIds = [];
                $categoryIds = $this->filterPostableCategoryIds($catModel, $categoryIds);
                $memberModel->setCategories($id, $categoryIds);
                Log::record('member', 'edit', $id, $member['username'] ?? '');
                redirect(admin_url('Member') . '&updated=1');
            } else {
                $this->adminDisplay('member_form', [
                    'categories'  => $categories,
                    'roles'       => $roles,
                    'selectedCats' => input('categories', [], 'post'),
                    'error'       => $result['message'],
                    'admin'       => $this->getAdmin(),
                    'isEdit'      => true,
                    'member'      => $member,
                    'formData'    => [
                        'email'        => input('email', '', 'post'),
                        'phone'        => input('phone', '', 'post'),
                        'display_name' => input('display_name', '', 'post'),
                        'status'       => input('status', 1, 'post'),
                        'gender'       => input('gender', 0, 'post'),
                        'address'      => input('address', '', 'post'),
                        'role_id'      => input('role_id', 0, 'post'),
                    ],
                ]);
                return;
            }
        }

        // GET: 显示编辑表单
        $selectedCats = $memberModel->getOwnCategories($id);

        $this->adminDisplay('member_form', [
            'categories'  => $categories,
            'roles'       => $roles,
            'selectedCats' => $selectedCats,
            'error'       => '',
            'admin'       => $this->getAdmin(),
            'isEdit'      => true,
            'member'      => $member,
            'formData'    => [],
        ]);
    }

    /**
     * 删除会员
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Member'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('Member') . '&error=' . urlencode('无效的会员ID'));
        }

        $memberModel = $this->model('Member');
        $member = $memberModel->findById($id);

        if (!$member) {
            redirect(admin_url('Member') . '&error=' . urlencode('会员不存在'));
        }

        // 删除会员的栏目权限
        $memberModel->setCategories($id, []);

        // 删除会员
        $memberModel->deleteById($id);

        Log::record('member', 'delete', $id, $member['username'] ?? '');
        redirect(admin_url('Member') . '&deleted=1');
    }

    /**
     * 处理头像上传
     * @param array  $file $_FILES['avatar']
     * @param string $oldAvatar 旧头像路径（用于删除旧文件）
     * @param int    $memberId 头像归属的会员 ID（用于 uploads/avatar/{ID}/ 落盘）
     * @return string|array 新头像路径或错误数组
     */
    private function uploadAvatar($file, $oldAvatar = '', $memberId = 0) {
        // 扩展名白名单
        $allowedExt  = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        $allowedMime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $maxSize = 2 * 1024 * 1024; // 2MB

        // 检查真实文件头（服务端不可信客户端 Content-Type）
        $imageInfo = @getimagesize($file['tmp_name']);
        if (!$imageInfo || !in_array($imageInfo['mime'], $allowedMime, true)) {
            return ['error' => '头像格式错误，仅支持 jpg/png/gif/webp'];
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) {
            return ['error' => '头像格式错误，仅支持 jpg/png/gif/webp'];
        }
        if ($file['size'] > $maxSize) {
            return ['error' => '头像文件过大，最大 2MB'];
        }

        // 头像按会员归属落盘：uploads/avatar/{会员ID}/（会员 ID 缺失时回退 uploads/avatar/）
        $memberId = (int)$memberId;
        $avatarRelDir = $memberId > 0 ? ('avatar/' . $memberId . '/') : 'avatar/';
        $uploadDir = dirname(__DIR__, 2) . '/uploads/' . $avatarRelDir;
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        // 统一输出为 .jpg，通过画布重绘消除恶意元数据与图像马
        $filename = 'avatar_' . time() . '_' . mt_rand(1000, 9999) . '.jpg';
        $filepath = $uploadDir . $filename;

        $rebuilt = $this->rebuildImage($file['tmp_name'], $imageInfo['mime'], $filepath);
        if (!$rebuilt) {
            return ['error' => '头像处理失败，请重试'];
        }

        if (!empty($oldAvatar)) {
            $oldPath = dirname(__DIR__, 2) . $oldAvatar;
            if (file_exists($oldPath)) {
                unlink($oldPath);
            }
        }
        return '/uploads/' . $avatarRelDir . $filename;
    }

    /**
     * 画布重绘图像：重建图像并统一输出为 JPEG，消除潜在的恶意元数据与图像马
     * @param string $srcPath 源文件路径
     * @param string $mime 源文件 MIME 类型
     * @param string $destPath 目标文件路径
     * @return bool
     */
    private function rebuildImage($srcPath, $mime, $destPath) {
        switch ($mime) {
            case 'image/jpeg':
                $src = @imagecreatefromjpeg($srcPath);
                break;
            case 'image/png':
                $src = @imagecreatefrompng($srcPath);
                break;
            case 'image/gif':
                $src = @imagecreatefromgif($srcPath);
                break;
            case 'image/webp':
                $src = @function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($srcPath) : false;
                break;
            default:
                return false;
        }
        if (!$src) {
            return false;
        }

        $width  = imagesx($src);
        $height = imagesy($src);
        if ($width <= 0 || $height <= 0) {
            imagedestroy($src);
            return false;
        }

        $dst = imagecreatetruecolor($width, $height);
        imagecopy($dst, $src, 0, 0, 0, 0, $width, $height);
        imagedestroy($src);

        $ok = imagejpeg($dst, $destPath, 90);
        imagedestroy($dst);
        return $ok;
    }

    /**
     * 可投稿栏目清单：栏目「允许会员投稿」开启，且所属模型「允许前台投稿」开启
     *
     * 默认只有文章栏目满足（文章模型默认允许投稿）；非文章模型需在模型配置中显式开启。
     *
     * @param mixed $catModel 栏目模型
     * @return array
     */
    private function postableCategories($catModel)
    {
        $rows = $catModel->findAll('*', 'status = 1', [], 'sort_order ASC, id ASC');
        $out  = [];
        foreach ($rows as $row) {
            if ((int)(isset($row['member_post']) ? $row['member_post'] : 0) !== 1) {
                continue;
            }
            $model = strtolower(trim((string)(isset($row['model']) ? $row['model'] : 'article')));
            if (!$this->modelAllowsMemberPost($model)) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * 模型是否允许前台投稿（异常时按 article 默认口径兜底）
     *
     * @param string $model
     * @return bool
     */
    private function modelAllowsMemberPost($model)
    {
        try {
            return \qbcms\Core\ModelRegistry::instance()->allowsMemberPost((string)$model);
        } catch (\Throwable $e) {
            return ((string)$model === 'article');
        }
    }

    /**
     * 过滤提交上来的栏目 ID：只保留「可投稿」栏目
     *
     * @param mixed $catModel    栏目模型
     * @param array $categoryIds 提交的栏目 ID
     * @return int[]
     */
    private function filterPostableCategoryIds($catModel, array $categoryIds)
    {
        $allowed = [];
        foreach ($this->postableCategories($catModel) as $row) {
            $allowed[(int)$row['id']] = true;
        }
        $out = [];
        foreach ($categoryIds as $cid) {
            $cid = (int)$cid;
            if ($cid > 0 && isset($allowed[$cid])) {
                $out[] = $cid;
            }
        }
        return array_values(array_unique($out));
    }
}
