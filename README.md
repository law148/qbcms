# QBCMS（启步内容管理系统）

> 轻量级 PHP 内容管理系统，当前版本 **v1.11.0**
>
> 本文档面向 QBCMS 通用源码版本；面向特定站点部署的私有主题模板及官方后台专有模块不包含在本文档说明范围内。

QBCMS（启步内容管理系统）是一款自研的轻量级 PHP 内容管理系统，基于原生 PHP 开发、无第三方框架依赖，采用 PDO 抽象层同时支持 MySQL 与 SQLite。系统内置字段级「内容模型」引擎、静态化与动态数据 API 混合输出、对第三方开放的签名接口与细粒度 RBAC 权限体系，开箱即用，适合企业官网、政务站点等内容型网站建设。

作者：金恒（QQ：372324643）  
著作权人：钱金纯（法律权属以 LICENSE 为准）  
官网：[www.qbcms.com](http://www.qbcms.com)  
QQ交流群：527445836

## 系统特色

- **零依赖自研框架**：不依赖 Composer 与任何第三方库，单机即可部署，源码完全可控；同一套代码同时兼容 MySQL 与 SQLite。
- **字段级内容模型**：后台可视化定义内容模型（字段名、类型、选项），系统自动建表与补列，并生成前后台的管理入口与前台标签，无需为每种业务内容编写专用代码。
- **静态化 + 动态数据混合**：首页、栏目、文章、单页、专题、留言与自定义模型页面均可生成静态 HTML，由 Web 服务器直接命中；浏览量、评论、点赞等实时数据通过动态数据 API 原地注入。
- **多态互动**：点赞 / 收藏 / 评论面向「文章 + 自定义模型内容」统一生效，不再局限于文章类型。
- **细粒度 RBAC**：管理员账号 — 管理角色 — 权限点三级体系，权限点可细分到具体自定义模型，后台菜单按权限自动收敛。
- **安全的对外接口**：内置「接口应用」管理，第三方调用统一经 HMAC-SHA256 签名、时间戳防重放、scope 授权与限流网关。
- **敏感配置加密**：SMTP 等敏感配置以本地独立密钥 AES-256-GCM 加密落库，密钥不进数据库、不进仓库、HTTP 不可达。
- **插件与 Hook 体系**：WordPress 风格的 Action/Filter 事件中心，插件与主题 ZIP 包一键安装；插件包支持签名与哈希白名单校验，主题包经 `theme.sign` 按「theme.json + 全部文件路径与哈希」验签。
- **业务办理过程可配置**：业务类型、表单定义、办理环节都是后台数据；业务受理后按环节生成办理进度，支持完成 / 退回 / 跳过 / 终止，环节回执与资料集中归档，不需要为每类业务写代码。
- **在线升级与结构自愈**：升级前自动备份、MD5 与 manifest 校验、增量覆盖；数据库结构由版本号驱动自动补齐新列、回填数据并迁移索引。

## 功能特性

### 前台功能

- **栏目与文章**：多级栏目、栏目别名、文章发布与编辑、浏览量统计
- **内容模型页面**：自定义模型（如产品、招聘、案例）的列表页与详情页，模板可按模型绑定
- **专题与标签**：专题列表/详情页、标签云、标签文章列表
- **单页**：别名 URL 单页（如 `/page/about-us.html`）
- **留言与评论**：留言板（分类、审核、回复与最后修改时间）、文章与模型内容评论（审核）
- **多态互动**：文章与自定义模型内容的点赞、收藏、评论
- **会员系统**：注册/登录/找回密码、个人中心（资料、我的评论、我的留言、收藏、点赞）
- **会员投稿**：创建/编辑/删除投稿，后台审核
- **业务办理（会员端）**：提交申请、查看「我的业务」与办理进度、按可见性下载环节回执、接收站内信
- **相册 / 图集**：由内置「相册」内容模型提供（图集照片 + 单张说明），栏目绑定后生成列表页与详情页；不再依赖独立插件
- **站内搜索**：支持文章/作者/评论搜索，范围由后台配置控制
- **友情链接**：前台申请、后台审核
- **Sitemap**：动态生成 `sitemap.xml`
- **动态数据 API**：文章正文、浏览量、评论数、点赞/收藏数等免鉴权 JSON 端点，供静态 HTML 页面 AJAX 注入实时数据

### 后台功能

- **控制台**：站点概况与快捷入口
- **内容中心**：内容模型（字段引擎）、栏目管理、文章管理、专题管理、单页管理、标签管理、回收站；被栏目绑定的自定义模型会自动生成「{模型名}管理」入口
- **会员互动**：会员管理、会员角色、评论管理、消息管理、留言管理（含留言设置与留言类别）、投稿审核
- **业务中心**：业务工作台、业务配置（业务类型与表单）、办理环节、附件汇总、交易记录、支付订单
- **站点展示**：轮播图管理、友情链接、链接分组
- **系统工具**：网站设置、日志管理、Hook 调试、数据库备份、静态 HTML 生成、上传管理、应用中心（插件与主题）、接口应用（对外 API）、统计分析（仅官网版）、系统更新
- **管理权限**：管理员账号、管理角色，内置 RBAC 细粒度权限体系
- **模板标签**：标签手册、标签生成器、自定义标签、模板在线编辑

### 基础能力

- RBAC 权限 + 操作日志 + CSRF 防护 + 登录验证码 + 后台 IP 黑白名单
- 目录/文件安全防护（配置文件、数据库文件、上传目录脚本访问拦截）
- 出站 HTTPS 统一证书链校验（站点设置 > php.ini `curl.cainfo` > 随包根证书；校验失败即失败，不做静默降级）
- 敏感配置加密（SMTP 密码/授权码以 AES-256-GCM 加密存储）
- 插件系统（Hook 事件中心、ZIP 包一键安装、签名与哈希白名单校验）
- 对外接口（签名鉴权、防重放、scope 授权、按应用与 IP 限流）
- 在线升级（自动备份 → MD5 校验 → 增量覆盖 → 数据库结构自愈）
- 静态 HTML 生成（含分页）与模板/数据分域缓存
- URL 伪静态（Apache / IIS / Nginx 均支持，未配置重写时也能工作）

## 授权与许可

本项目以 [MIT 许可协议](LICENSE) 发布：可自由使用、修改、分发与商业使用，只需保留版权声明与许可声明（随附 `LICENSE` 文件）。二次开发或再分发时请一并保留该许可文件。

## 运行环境

| 项目      | 要求                                                |
| ------- | ------------------------------------------------- |
| PHP     | 7.3 及以上（推荐 7.4~8.5 环境；低于 7.3 会因语法特性直接报错）   |
| 必需扩展    | PDO（MySQL 或 SQLite 驱动至少其一）                        |
| 可选扩展    | ZipArchive（在线升级与插件 ZIP 安装）、GD（验证码与图片水印；无 GD 时验证码自动降级为纯文本模式） |
| Web 服务器 | Apache / IIS / Nginx                              |
| 目录权限    | `install/`、`cache/`、`uploads/`、`data/` 需具备写入权限    |
| 依赖      | 零第三方依赖，无需 Composer                                |

## 快速安装

1. 将程序文件上传至站点根目录；
2. 确认 `install/`、`cache/`、`uploads/`、`data/` 目录存在且可写（缺失时安装程序会自动创建）；
3. 浏览器访问 `/install/` 进入安装向导，按 4 步完成：  
   安装须知 → 环境检测 → 配置安装 → 完成；
4. **数据库选择**：默认推荐 SQLite（免配置，自动生成 `data/qbcms+随机或自定义后缀.db`）；如需高性能或已有 MySQL 环境，可切换为 MySQL 并填写连接信息；
5. **表前缀**：默认 `qbcms_`，多站点共用同一数据库时可修改前缀区分；
6. **后台目录**：默认 `admin`，建议安装时修改为自定义名称（如 `manage`、`houtai`）以降低被扫描风险；
7. 安装成功后自动生成 `config.php` 与 `data/`、`uploads/` 目录防护文件；安装完成系统会自动清理 `install` 目录，如清理失败请手动删除，防止他人重入安装向导；
8. 配置伪静态（可选但推荐）：
   - Apache：使用根目录 `.htaccess`（已内置）；
   - IIS：使用根目录 `web.config`（已内置）；
   - Nginx：**必须显式声明防护与重写规则**（Nginx 不读 `.htaccess`），完整配置见随全量包提供的 `deploy/nginx.conf`，说明见下文「Nginx 部署配置」；
   - 未配置重写规则时，系统可通过 `index.php?c=Xxx&a=index` 及 Router 的 REQUEST_URI 解析正常访问。

后台默认地址为 `/admin/`，登录后进入控制台。

## Nginx 部署配置

`uploads/.htaccess`、`data/.htaccess` 只对 Apache 生效，`web.config` 只对 IIS 生效，**Nginx 不读取 `.htaccess`**。若 Nginx 站点只配了伪静态、没加防护规则，会出现两个真实风险：

- `uploads/` 下被写入的文件会被当作 PHP 执行（上传目录可写，属 RCE 面）；
- `data/` 下文件可被直接下载（含 `secret.key` 加密密钥、SQLite 库文件、会话与日志）。

完整配置见 `deploy/nginx.conf`，核心规则：

```nginx
location ^~ /data/      { deny all; return 403; }
location ^~ /cache/     { deny all; return 403; }
location =  /config.php { deny all; return 403; }

location ^~ /uploads/ {
    location ~* \.(php|php[0-9]|phtml|phar|pht|inc|jsp|asp|aspx|cgi|pl|py|sh|bat|cmd)$ {
        deny all; return 403;
    }
}

location ~ /\.(?!well-known) { deny all; return 403; }
location ~* \.(bak|sql|db|sqlite|log|lock|ini|conf|md)$ { deny all; return 403; }

location / { try_files $uri $uri/ /index.php?$query_string; }
```

两点不要改错：

1. **`^~` 前缀不能改成普通前缀**。`^~ /uploads/` 命中后就不再检查后面的 `location ~ \.php$`，这正是让 `uploads/*.php` 落到 `deny` 而不是交给 PHP-FPM 的关键；改成 `location /uploads/` 会重新走 PHP 正则，等于没加防护。
2. **`data/` 与 `cache/` 要整目录拒绝**，不要只拦扩展名——`secret.key` 没有特殊后缀，靠黑名单拦不住。

## 目录结构

```text
web/
├── index.php            前台入口（安装检测、站点开关、验证码拦截、插件启动、路由分发）
├── config.php           主配置文件（安装程序生成，含数据库等敏感信息，禁止外部访问）
├── captcha.php          验证码图片请求
├── .htaccess            Apache：安全加固 + 伪静态规则
├── web.config           IIS：安全过滤 + URL Rewrite（含 static/html 分页静态命中优先）
├── admin/               后台目录（目录名可通过 ADMIN_DIR 修改）
│   ├── index.php        后台入口（登录校验、IP 网关、路由分发）
│   ├── controllers/     后台控制器（命名空间 adminc\）
│   ├── views/           后台视图
│   └── assets/          后台静态资源（内置 KindEditor 编辑器；其他编辑器由插件提供）
├── app/
│   ├── Core/            框架核心（Controller、Database、Model、View、Router、Helper、
│   │                    Plugin、Hook、Log、Mailer、Watermark、StaticHtml、Updater、
│   │                    Captcha、Crypto、SecretBox、GuestbookTag、DynamicModel、
│   │                    FormService、BizRegistry、BizGate、BusinessAudit、BusinessNotifier、
│   │                    StageService、StageAttachments 等）
│   │   ├── Api/         对外接口网关（ApiGateway：签名、防重放、授权与限流）
│   │   └── Db/          数据库 DDL 与结构自愈（DDL、ModelSchema、BusinessSchema、
│   │                    AdminSchema、StageSchema）
│   └── plugins/         插件目录（发布包不集成任何插件；运行时由「应用中心 → 插件市场」按需安装）
├── controller/          前台控制器（命名空间 controller\）
├── model/               数据模型（继承 \qbcms\Core\Model）
├── template/            前台主题目录，每套主题一个子目录（发布包内置 default；其他主题经
│                        「应用中心 → 主题」安装后可用，主题可自带 member/ 覆盖会员中心模板）
├── static/              静态资源与静态 HTML 生成目录
│   ├── html/            生成的静态页面（运行时创建：首页 / 栏目 / 文章 / 单页 / 专题 / 留言 / 模型页面与分页）
│   ├── member/          会员中心资源与模板
│   ├── detail/          模型详情页样式与脚本
│   └── vendor/          第三方前端资源
├── cache/               缓存目录（模板编译、轮播、标签、模型注册表、静态产物等分域缓存）
├── data/                数据目录（SQLite 数据库、加密密钥等，受防护文件保护，禁止直接 HTTP 访问）
├── uploads/             上传目录（图片、附件、头像等，受防护文件保护，禁止脚本执行）
└── install/             安装向导（安装完成建议删除）
```

## 配置说明

`config.php` 由安装程序生成，常用常量如下：

| 常量                                                                       | 含义             | 说明                                            |
| ------------------------------------------------------------------------ | -------------- | --------------------------------------------- |
| `DB_TYPE`                                                                | 数据库类型          | `sqlite` 或 `mysql`                            |
| `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS` / `DB_CHARSET` | MySQL 连接配置     | 仅 MySQL 模式使用                                  |
| `DB_SQLITE_PATH`                                                         | SQLite 数据库文件路径 | 默认 `data/qbcms.db`，自定义后缀时为 `data/qbcms_后缀.db` |
| `DB_PREFIX`                                                              | 数据表前缀          | 默认 `qbcms_`                                   |
| `ADMIN_DIR`                                                              | 后台目录名          | 可改为 `manage`、`houtai` 等                       |
| `DEFAULT_TEMPLATE`                                                       | 默认前台主题         | 发布包内置 `default`，安装其他主题后可选                    |
| `DEBUG_MODE`                                                             | 调试模式           | 生产环境建议设为 `false`，避免错误信息外泄                     |
| `SITE_URL`                                                               | 站点地址           | 留空时自动识别                                       |
| `URL_REWRITE`                                                            | 是否开启伪静态        | 开启后 `url()` 等生成伪静态链接，需服务器配置对应重写规则             |
| `QBCMS_VERSION`                                                          | 当前版本号          | `1.11.0`                                      |

其余 `APP_PATH`、`CACHE_PATH`、`UPLOAD_PATH`、`INSTALL_PATH`、`ROOT_PATH`、`STATIC_PATH`、`TEMPLATE_PATH`、`MEMBER_TEMPLATE_PATH` 为路径常量，一般无需修改。

## 前台路由与 URL

系统支持伪静态 URL 与查询字符串两种形式。开启 `URL_REWRITE` 并配置重写规则后，主要 URL 如下：

| URL                                                                                                             | 说明                 | 控制器                                 |
| --------------------------------------------------------------------------------------------------------------- | ------------------ | ----------------------------------- |
| `/`                                                                                                             | 首页                 | `Home@index`                        |
| `/list-1.html`、`/list/1`、`/栏目别名/`                                                                               | 栏目列表               | `List@index`                        |
| `/article-1.html`、`/article/1`                                                                                  | 文章详情               | `Article@index`                     |
| `/栏目别名/1.html`                                                                                                  | 该栏目（文章型）下的文章详情     | `Article@index`                      |
| `/page/别名.html`                                                                                                     | 单页                 | `Page@show`                         |
| `/topic/`、`/topic/别名/`                                                                                          | 专题列表 / 专题详情        | `Topic@index` / `Topic@show`        |
| `/tag/`、`/tag/标签名/`                                                                                             | 标签云 / 标签文章列表       | `Tag@cloud` / `Tag@lists`           |
| `/模型前缀/`、`/模型前缀/page-N/`、`/模型前缀/1.html`                                                                        | 自定义模型列表（含分页）/ 详情    | `Content@index` / `Content@show`    |
| `/guestbook.html`                                                                                               | 留言板                | `Guestbook@index`                   |
| `/search/关键词/`                                                                                                  | 站内搜索               | `Search@index`                      |
| `/member/login`、`/member/register`、`/member/dashboard`、`/member/profile`、`/member/comments`、`/member/guestbook` | 会员中心               | `Member`                            |
| `/contribution/list`、`/contribution/create`                                                                     | 会员投稿               | `Contribution`                      |
| `?c=Sitemap`                                                                                                    | 生成 `sitemap.xml`   | `Sitemap@index`                     |
| `?c=Api&a=...`                                                                                                  | 前台动态数据 API（免鉴权）     | `Api`                               |
| `?c=Openapi&a=...`                                                                                              | 对外接口（签名鉴权）         | `Openapi`                           |
| `/link/apply/`                                                                                                  | 友情链接申请             | `Link@apply`                        |

> 自定义模型的旧路径 `/content/{模型}/…` 会 301 跳转到规范地址 `/{模型前缀}/…`。

## 模板引擎与标签

前台使用自研模板引擎（`app/Core/View.php`），支持 `{qbcms:}` 专属标签、`{include:}` 模板包含、`{var:}` / `{raw:}` 变量输出、`{if}` / `{foreach}` 条件与循环语法，以及 `[field:xxx]` 字段占位符。发布包内置 `default` 主题（其他主题安装后可用），模板文件位于 `template/{主题}/`；主题可在 `theme.json` 声明 `parent`，模板查找顺序为「当前主题 → 父主题链（最多 6 层，防循环）→ 默认主题」。

主题与插件同源分发：后台「应用中心」并列插件与主题两个入口，主题支持上传安装、在线市场安装与升级、卸载；安装前校验单根目录、`theme.json` 必填字段、包内禁止 `.php` 等可执行文件并做 Zip Slip 路径过滤，再用 `theme.sign` 验签；卸载不删除文件，整包移入 `data/backup/themes/`，内置 `default` 与当前启用主题受保护。

插件可通过 `app/plugins/{插件名}/templates/` 提供前台模板，渲染查找优先级为「主题目录 > 插件模板目录 > 默认主题」，因此插件模板无需改动主题即可生效，也可被主题同名模板覆盖；模板内可用 `@插件名/模板名` 显式引用插件自带模板。

常用标签示例：

| 标签                                       | 用途             | 常用参数                                                  | 示例                                   |
| ---------------------------------------- | -------------- | ----------------------------------------------------- | ------------------------------------ |
| `{qbcms:arclist}`                        | 文章列表，最常用内容标签   | `cid`（支持 `1,2,3` 多栏目）、`tid`、`num`、`by`、`order`、`page`、`thumb` | `{qbcms:arclist cid="1" num="10" thumb="1"}`   |
| `{qbcms:article}`                        | 单篇文章           | `id`                                                  | `{qbcms:article id="1"}`             |
| `{qbcms:catlist}`                        | 栏目列表           | `pid`、`num`                                           | `{qbcms:catlist pid="0" num="10"}`   |
| `{qbcms:category}`                       | 单个栏目           | `id`                                                  | `{qbcms:category id="1"}`            |
| `{qbcms:contentlist}`                    | 自定义模型内容列表      | `name`、`num`、`page`、`keyword`、`by`、`order`、`thumb`     | `{qbcms:contentlist name="auto" num="20" thumb="1"}` |
| `{qbcms:content}`                        | 自定义模型单条内容      | `name`、`id`                                           | `{qbcms:content name="auto" id="auto"}` |
| `{qbcms:contentlist_pagination}`         | 自定义模型列表分页栏     | `name`、`num`                                          | `{qbcms:contentlist_pagination name="auto" num="20"}` |
| `{qbcms:slider}`                         | 轮播图            | `name`、`id`                                           | `{qbcms:slider name="首页Banner"}`     |
| `{qbcms:linklist}`                       | 友情链接           | `gid`、`num`                                           | `{qbcms:linklist gid="0"}`           |
| `{qbcms:tagcloud}`                       | 标签云            | `num`                                                 | `{qbcms:tagcloud num="30"}`          |
| `{qbcms:topiclist}`                      | 专题列表           | `num`                                                 | `{qbcms:topiclist num="10"}`         |
| `{qbcms:topic}`                          | 单个专题           | `id`                                                  | `{qbcms:topic id="1"}`               |
| `{qbcms:page}`                           | 单页内容           | `id`、`alias`                                          | `{qbcms:page alias="about"}`         |
| `{qbcms:guestbook}`                      | 留言列表           | `num`                                                 | `{qbcms:guestbook num="10"}`         |
| `{qbcms:guestbook_pagination}`           | 留言分页栏          | `num`                                                 | `{qbcms:guestbook_pagination num="10"}` |
| `{qbcms:guestbook_form}`                 | 留言表单           | `class`                                               | `{qbcms:guestbook_form}`             |
| `{qbcms:custom}`                         | 自定义标签（后台配置）    | `name`                                                | `{qbcms:custom name="hot_articles"}` |
| `{include:header.html}`                  | 包含模板（最多 3 层嵌套） | `file`                                                | `{include:header.html}`              |
| `{qbcms:site_name}` 等                    | 站点变量           | `site_name`、`site_logo`、`site_keywords` 等             | `{qbcms:site_name}`                  |
| `{qbcms:version}`                        | 输出系统版本号        | —                                                     | `{qbcms:version}`                    |

| `{var:xxx}` / `{raw:xxx}`                | 输出控制器变量        | `page_title`、`pagination`、`breadcrumb` 等              | `{var:page_title}`                   |
| `{if $var}` / `{foreach $list as $item}` | 条件分支 / 循环      | —                                                     | `{if $is_top}...{else}...{/if}`      |
| `[field:xxx length=N]`                   | 字段占位符（可截字）     | `length`                                              | `[field:title length=20]`            |
| `{var:pagination}`                       | 分页栏            | —                                                     | `{var:pagination}`                   |

> 自定义模型内容的循环体同时支持 `[field:all]`（整条记录渲染）与 `[field:字段名]`（单字段输出），并派生 `url`、`time`、`date`、`datetime`、`model_name` 等字段。

后台「模板标签 → 标签手册」内置全部标签参数与示例的可视化文档；「标签生成器」可交互式生成标签代码并即时预览；「自定义标签」支持在后台配置数据源、条件与模板，并支持标签级缓存。

## 内容模型（字段引擎）

「内容中心 → 内容模型」用于在后台可视化管理内容模型，无需编写代码即可扩展业务内容类型：

- **模型管理**：新建 / 编辑 / 删除动态内容模型，逐字段配置名称、显示标题、字段类型、选项、是否必填、列表是否展示等；系统会自动创建（或补齐）对应数据表结构；
- **内置模型只读**：文章、单页、专题为系统内置模型，在「内容模型」中仅供查看，不允许编辑或删除；
- **栏目绑定**：在「栏目管理」的栏目表单中为该栏目选择「内容模型」与列表/详情模板；栏目创建后，系统前台即以 `/{栏目前缀}/` 提供该模型的列表页与详情页；
- **自动菜单**：被栏目绑定的自定义模型会在「内容中心」自动生成「{模型名}管理」入口，模型停用或删除后入口自动消失；
- **字段类型驱动表单**：自定义模型的增删改查表单由字段类型驱动，后台无需为每种内容单独开发控制器与视图；
- **权限细分**：模型定义入口使用父权限键 `content_model`，各模型的内容管理使用子权限键 `content_model_{模型名}`，可对管理员按模型分别授权；
- **前台标签**：模型列表/详情通过 `{qbcms:contentlist}`、`{qbcms:content}`、`{qbcms:contentlist_pagination}` 调用。

> **更新内容维护约定**：本节只保留最近 2 个版本（当前版 + 上一版）。更早的版本说明已移入
> `release/QBCMS_v{版本}_发布说明_{日期}.md` 与官网更新日志；发版时若本节超过 2 个版本小节，
> 删除最老的一段。

## v1.11.0 更新内容

本版为 `1.11.0`，可从 `1.10.x` 直接升级；无数据库结构变更，新增索引由升级后首次访问自动补齐。

- **自定义标签导入 / 导出**：后台「自定义标签」新增「导入」「导出全部」与每条记录的「导出」，导出为 JSON（含 schema 版本、站点、导出时间与条数）；导入支持上传 `.json` 或直接粘贴，同名标签可选「跳过 / 覆盖 / 重命名新建」，逐条显示结果与原因；导入前校验标识格式、数据源白名单、2MB 与 200 条上限，成功写入后自动清标签与页面缓存，开启静态化时提示重建。列表支持勾选批量操作：批量导出所选标签、批量删除（删除同步清片段缓存与页面缓存）。
- **文章与业务表复合索引**：新增 10 条索引（文章 6 条、业务 4 条），与真实查询的 WHERE 与 ORDER BY 对齐；安装与升级后由系统幂等自动补齐，无需手工执行 SQL。万条级实测：首页 92ms→0.14ms、深分页 164ms→2.75ms、后台文章列表 95ms→0.14ms、会员业务列表 1.47ms→0.20ms、我的待办计数 3.57ms→0.08ms。MySQL 5.7 会忽略索引方向，降序排序仍由数据库排序完成。

## v1.10.1 更新内容

本版为 `1.10.1`，不含数据库结构变更；按发版规程只出升级包。

- **模板编辑器**：标签区新增行号栏，保存失败自动滚到出错行并标红；修复三处校验误报——成对 `slider` 不再被当成「多余的闭合标签」、`search_url`/`tag_cloud_url` 等单标签不再被要求闭合、一行内写多个块标签不再被判「不匹配」。
- **自定义内容支持系统标签**：片段内可直接写 `{qbcms:arclist}`、`{qbcms:catlist}`、`{qbcms:slider}` 等，用来拼效果组合；带递归防护（最多嵌套 5 层、引用自身输出空）、保存前语法校验（`{include}`/`{if}`/`{foreach}` 会给出可读提示）、保存后自动清页面缓存，开启静态化时清空静态页需重建。
- **自定义内容编辑页重排**：改为「主编辑区 + 右侧固定栏」，预览常驻且打开即渲染，调用代码随「内容标识」实时更新并可一键复制，内容框支持 Tab 缩进。
- **字段管理列表**：「可搜索」「排序」两列与表头错位已修正，复选框与排序值各归其位。

## 业务办理（v1.8.0）

「业务中心」把会员提交的申请按类型与环节推进，整个过程由后台配置驱动：

- **业务类型**：在「业务配置」新建类型，绑定表单定义与落库内容模型，可设启用、排序、名额、默认栏目、收费与支付方式；类型启用且表单就绪后前台才出现入口。
- **表单定义**：在「表单管理」按字段维护会员端表单，字段类型决定表单控件与详情展示。
- **办理环节**：按业务类型维护环节（顺序、名称、环节键、是否需要材料、是否可退回、是否可跳过、进入/完成是否通知会员、启停），支持从其他类型复制。已被业务使用的环节受历史保护：不能删除、不能改业务类型与环节键，只能改名、调序、停用；每种类型至少保留一个启用环节。环节配置只对之后新受理的业务生效，已受理业务按受理时的快照继续。
- **办理进度**：业务受理后按启用环节生成进度（`business_stage`），支持完成、退回补充材料、跳过、终止与恢复；首环节完成不改变业务主状态，末环节完成置「已完成」，每次变动可按配置给会员发站内信。
- **资料与回执**：环节办理时可上传回执并标记「会员可见」；「附件汇总」按业务集中查看申请材料与环节资料、逐份切换可见性、导出 CSV、按业务打包 zip（包内含分项目录与附件清单）。
- **前台入口**：会员端「我的业务」显示申请产品、业务类型、办理进度与可见附件，不展示内部资料。
- **权限键**：`business`（业务办理）、`business_type`（业务类型）、`business_form`（表单管理）、`stage_def`（办理环节）、`attachment`（附件汇总）、`business_trade`（交易记录）、`payment`（支付订单）。

## 接口应用（对外 API）

「系统工具 → 接口应用」用于为第三方系统开放受控的只读接口：

- **应用管理**：新建接口应用，系统生成 `app_key` 与 `app_secret`（`app_secret` 仅在创建/重置时展示），可启停应用、按需授权 scope、随时重置密钥；
- **统一入口**：`{SITE_URL}/index.php?c=Openapi&a={action}`；控制器不继承后台基类，由 `ApiGateway` 统一承担鉴权；
- **鉴权流程**：`ApiGateway::guard($scope)` 集中完成「应用识别 → 状态校验 → 时间戳防重放 → 签名校验 → scope 授权 → 限流」六步；
- **签名算法**：`stringToSign = app_key + "\n" + timestamp + "\n" + METHOD + "\n" + path + "\n" + canonicalQuery`，`X-Sign = hash_hmac('sha256', stringToSign, app_secret)`（小写十六进制）；请求需携带 `X-App-Key`、`X-Timestamp`、`X-Sign` 三个请求头；时间戳窗口为 300 秒，签名计算时排除 `c`、`a`、`_token` 及以下划线开头的查询参数；
- **可用 scope**：`content.read`（读取文章与栏目）、`stats.read`（读取站点统计）；
- **接口动作**：`ping`（连通性检查，仅需通过鉴权）、`articles`（文章列表）、`article`（文章详情）、`categories`（栏目列表）、`counts`（站点统计）；
- **限流与响应**：按「应用 + IP」限流（窗口 60 秒）；错误码 400 参数错误 / 401 凭证无效或签名不符 / 403 应用停用或 scope 不足 / 429 请求超频；
- **数据表**：`api_apps`、`api_rate_limits`；接口只读，不改动既有业务数据。

## 插件系统

- 插件存放于 `app/plugins/`，每个插件一个子目录，包含 `plugin.json`（名称、标题、版本、依赖、权限声明、后台菜单、hooks）与 `Plugin.php`（继承 `\qbcms\Core\Plugin`）；
- `PluginManager` 负责扫描插件、安装（执行 SQL）、启用/停用（`enabled.flag`）、卸载（执行 uninstall SQL）以及 ZIP 包上传安装，支持依赖检测与版本兼容检查；
- 提供的 Hook 事件中心（Action / Filter，类似 WordPress），核心在关键点触发事件，插件注册回调实现扩展；插件也可通过 hooks 注册自定义模板标签；
- **安装包校验**：通过后台上传 ZIP 安装时，系统同时校验「安装包哈希白名单」与「数字签名」两条通道，满足其一即放行；携带签名但验签失败的安装包一律拒绝；未登记且无有效签名的安装包仅在开发者模式下可安装；
- **发布包不集成任何插件**：插件与编辑器（TinyMCE / UEditor）统一由「应用中心 → 插件市场」按需在线安装，未安装时后台使用内置 KindEditor；原「表单」插件已在 v1.6.0 退场，能力由内核表单服务（FormService）与通用业务机制承接，不再随包分发，也不再从插件市场安装；相册不再以插件形式提供，改由内置「相册」内容模型承载。

## 业务扩展方式（v1.8.0 起）

新增业务默认走「后台可配 + 一套机制承载多种业务」，不为自己开专用分支：

- **后台配置为主**：在「业务中心 → 业务配置」新建业务类型、绑定表单与落库模型；在「办理环节」按业务类型维护环节（顺序、需材料、可退回、可跳过、通知与启停）。类型、表单、环节都是数据，不需要改代码，也不需要装插件。
- **只依赖公共设施**：`{prefix}business`（业务记录）、`{prefix}business_stage`（环节进度）、`{prefix}message`（站内信）与 `Mailer`（邮件）；业务字段写入业务快照，不自建专用业务表。
- **表单由字段驱动**：表单定义在「表单管理」维护，字段类型直接决定会员端表单控件与后台详情展示。
- **可选插件**：行业专属逻辑（对接外部系统、特殊计算等）可做成插件通过 hooks 接入，并复用上述公共设施；插件不是新业务的必要条件。

提交入口由 `BizGate` 三层判定（启用开关 → 栏目已发布可见 → 角色有权限），写入经 `FormService` 收口；
审核与落库由 `BusinessAudit` 统一处理（通过时先写内容模型再流转状态），办理过程由 `StageService` 按环节快照推进，
通知由 `BusinessNotifier` 发出；资料归档见「附件汇总」。会员侧统一收敛到「我的业务 / 我的消息」。

插件形态的业务示例与清单字段见开发文档 `docs/business-plugin-spec.md`（描述插件写法，不是新业务的必选路径）。

## 后台管理

后台采用按业务分组的两级菜单，菜单项按当前管理员权限自动隐藏（以通用版本为准）：

- **控制台**：仪表盘
- **系统工具**：网站设置、日志管理、Hook 调试、数据库备份、静态 HTML、上传管理、应用中心、接口应用、统计分析（仅官网版）、系统更新
- **内容中心**：内容模型、栏目管理、文章管理（被栏目绑定的自定义模型在此自动追加「{模型名}管理」）、专题管理、单页管理、tags 管理、回收站
- **会员互动**：会员管理、会员角色、评论管理、消息管理、留言管理、留言设置、留言类别、投稿审核
- **业务中心**：业务工作台、业务配置（业务类型与表单）、办理环节、附件汇总、交易记录、支付订单
- **站点展示**：轮播图管理、友情链接、链接分组
- **管理权限**：管理员账号、管理角色
- **模板标签**：标签手册、标签生成器、自定义标签、模板编辑

权限体系为「管理员账号 — 管理角色 — 权限点」三级 RBAC，后台控制器通过 `hasPermission('perm_key')` 控制操作权限，菜单按权限自动隐藏；自定义模型内容管理进一步按模型细分权限点（`content_model_{模型名}`），实现按模型授权。「内容模型」定义入口采用精确权限判定，仅持有子权限的管理员只看到对应模型的内容管理入口。

## 安全机制

- **目录防护**：根目录 `.htaccess` / `web.config` 禁止访问 `config.php`、敏感扩展名（`sql/db/sqlite/log/md/lock/bak/env/ini/yml/yaml/key` 等）与目录列表；`data/`、`uploads/` 目录另有防护文件（安装时自动生成/补齐），阻止数据库文件、加密密钥与上传目录脚本被直接 HTTP 访问；
- **源码防护**：`app/` 目录源码禁止直接 HTTP 访问（插件 `assets/`、`php/` 端点除外），避免框架与插件源码被直接读取；
- **认证安全**：管理员与会员密码均使用 `password_hash` 存储、`password_verify` 校验；后台登录默认开启验证码；支持后台 IP 黑白名单；后台目录名可自定义防扫描；
- **请求安全**：会话统一安全参数并生成 CSRF Token，写操作校验；前后台控制器/方法名均做白名单校验，防止类名注入；输入统一过滤、输出统一转义，模板 `{raw:}` 输出限制为控制器预渲染的安全 HTML；
- **敏感配置加密**：SMTP 密码、授权码等敏感配置以 `AES-256-GCM` 加密后落库，密钥为本地独立文件（`data/secret.key`，32 字节随机），不进数据库、不进日志、不进发布包，且 HTTP 不可达；解密失败或密钥缺失时安全降级；
- **对外接口安全**：对外接口统一经 `ApiGateway` 完成应用识别、状态校验、时间戳防重放、HMAC-SHA256 签名校验、scope 授权与限流；接口控制器不继承后台基类，避免误用后台会话；
- **插件安装安全**：插件 ZIP 包同时校验哈希白名单与数字签名；携带签名但验签失败、或未登记且无有效签名的包在非开发者模式下拒绝安装；
- **权限安全**：RBAC 权限点控制前后台操作，支持按自定义模型细分权限；支持文章会员阅读权限，以及业务类型、办理环节、附件汇总等后台权限分别授权；
- **运维安全**：安装锁 `install/.installed` 阻止重复安装；安装完成自动清理 `install` 目录；`config.php` 含数据库密码等敏感信息，禁止提交到公开仓库或暴露给第三方。

## 静态化、缓存与在线升级

- **静态 HTML**：首页、栏目、文章、单页、专题（列表/详情）、留言板、自定义模型（列表页/详情页）变更时触发静态页面生成，统一输出至 `static/html/`，Web 服务器优先命中静态文件以减少动态请求；栏目与模型列表的分页产物同步静态化（`/{栏目前缀}/page-N.html`、`/list/{id}_pN.html`），并由 `web.config` / `.htaccess` 保证命中静态文件优先、未命中回退动态；配合前台动态数据 API 注入评论区、浏览量等实时数据；
- **缓存分域**：模板、轮播、标签、模型注册表、静态产物按域管理，后台「清除缓存」与升级流程按域清理；
- **系统更新**：后台「系统更新」可配置更新服务器地址，自动检测新版本（默认 24 小时降频缓存）；升级前自动备份数据库与文件，下载升级包后校验 MD5 与 manifest，覆盖时排除 `config.php`、`uploads/`、`data/`、`static/`、`cache/`、`install/`、`app/plugins/`（插件由站点自管，不替换也不删除）等关键目录，并按升级包 manifest 执行增量 SQL；
- **结构自愈**：数据库结构由 `SCHEMA_REVISION` 驱动，在安装与升级时自动补齐新增列、回填数据并迁移索引（对 SQLite / MySQL 双库幂等生效）；升级包可携带旧插件退场等清理 SQL；管理员昵称列、业务表与办理环节表等结构由运行时幂等自愈补齐（`AdminSchema` / `BusinessSchema` / `StageSchema`），升级后无需手工执行 SQL；
- **数据库备份**：后台一键备份、下载与恢复（DatabaseBackup）。

## 二次开发

- **命名空间与自动加载**：
  | 命名空间          | 目录                   |
  | ------------- | -------------------- |
  | `qbcms\Core\` | `app/Core/`          |
  | `controller\` | `controller/`        |
  | `adminc\`     | `admin/controllers/` |
  | `model\`      | `model/`             |
  | `plugin\`     | `app/plugins/`       |
- **前台控制器**：新建 `controller\XxxController` 继承 `\qbcms\Core\Controller`，类方法即 action，通过 URL `index.php?c=Xxx&a=index&id=1` 或伪静态 `/xxx-1.html` 访问；
- **后台控制器**：新建 `adminc\XxxController`，可使用 `hasPermission()` 做权限控制，并在后台菜单中挂载；
- **模型**：继承 `\qbcms\Core\Model` 并声明 `protected $table`，即可获得常用 CRUD 能力；业务内容优先通过后台「内容模型」定义，无需新建专用控制器；
- **模板标签**：可在模板引擎标签注册表扩展，或由插件通过 hooks 注册 `template_tags`；标签级缓存可通过后台自定义标签配置；
- **Hook**：使用 `\qbcms\Core\Hook` 的 Action / Filter 机制在关键点插入自定义逻辑（如通知、日志、内容过滤）；
- **对外接口**：新增对外接口动作时，在 `controller\OpenapiController` 中调用 `ApiGateway::guard($scope)` 完成鉴权，保持统一的签名与限流语义；
- **数据库**：统一通过 `Database::getInstance()` 取得 PDO 单例，SQL 兼容 MySQL 与 SQLite，多库 SQL 注意使用 `{PREFIX}` 风格或按数据库类型分支；结构变更可通过 `DDL` / `ModelSchema` 声明，由安装与升级流程自动同步；业务、管理员昵称、办理环节的结构自愈分别在 `BusinessSchema`、`AdminSchema`、`StageSchema`。

## 许可与声明

QBCMS 永久免费、开源，可免授权用于商业项目。

本软件仅供合法用途使用，按“原样”提供，不提供任何明示或默示的担保。使用者应自行承担因使用本软件产生的全部风险与后果；确保使用行为符合所在地法律法规，禁止利用本系统从事违法违规活动。安装即视为同意上述条款（详见安装程序「安装须知」）。