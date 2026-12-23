# Directory-Lister-CN

基于 [DirectoryLister 2.7.2](https://github.com/DirectoryLister/DirectoryLister/releases/tag/2.7.2) 的目录浏览站点。支持 Cloudflare R2 私有桶和服务器本地目录，公开提供目录浏览和下载。文件由站外工具上传。

最新正式版：[1.0.2（下载与更新日志）](https://github.com/DearTanker/Directory-Lister-CN/releases/tag/cn-object-v1.0.2)。

## 使用 aaPanel 部署

### 1. 创建站点并上传发布包

在 aaPanel 的「网站」中创建站点，选择 64 位 PHP 8.3 或以上的 8.x 版本。使用 R2 时，确认 PHP 已启用 OpenSSL、SimpleXML 和 `allow_url_fopen`。部署后通过站点的 HTTPS 域名访问。项目无需安装 Composer 或上传 `vendor/`。

解压发布 ZIP，把其中的 `public/` 上传到站点目录。通过 SSH 上传或解包时，将程序文件设为 aaPanel 站点使用的属主和组（例如 `www:www`），目录权限可设为 `755`，文件权限可设为 `644`。在「网站 → 站点设置 → 网站目录」中，手动将运行目录设为 `/public`。

### 2. 配置存储和 `.env`

复制 [.env.example](./.env.example) 为 `.env`，与 `public/` 放在同一级。以下以 `/www/wwwroot/files.example.com/` 为例。

```text
/www/wwwroot/files.example.com/
├── .env
└── public/
    ├── index.php
    ├── resources/
    └── robots.txt
```

确保 `.env` 只有管理员和本站 PHP 运行账号可读。例如 PHP-FPM 组为 `www` 时，可将其设为 `root:www`、权限 `640`。真实配置由 Git 忽略，发布包仅带占位示例。部署环境注入的同名变量优先于 `.env`。

| 变量 | 用途 |
| --- | --- |
| `STORAGE_DRIVER` | `r2`（默认）读取 Cloudflare R2，`local` 读取本地目录。 |
| `LOCAL_ROOT` | 本地模式必填。要公开浏览的独立数据目录的绝对路径，须位于 `public/` 之外。 |
| `R2_ENDPOINT` | R2 S3 API HTTPS 地址，需要填入 Cloudflare 账户 ID。若存储桶指定了管辖区，使用对应的端点。 |
| `R2_BUCKET` | 目标私有桶的名称。 |
| `R2_PREFIX` | 对外浏览的根前缀。留空浏览桶根，如填 `releases/`，其中的 `releases/linux/app.zip` 将映射到本站的 `/linux/app.zip`。 |
| `R2_ACCESS_KEY_ID`、`R2_SECRET_ACCESS_KEY` | 限定到目标桶的 **Object Read only** 凭据。 |
| `DOWNLOAD_MODE` | `proxy`（默认）通过站点流式下载，支持 `HEAD` 和单段 `Range`。`presigned` 仅用于 R2，从站内 URL 跳转到 5 分钟有效的 R2 签名链接。 |
| `SITE_NAME` | 可选的浏览器标签页标题前缀。例如 `SITE_NAME="我的文件站"` 时，首页标题为 `我的文件站 - 目录列表：/`。未设置或留空时，保留原有标题。 |

#### R2 模式（默认）

在 Cloudflare R2 中创建私有桶并上传文件。创建仅限目标桶、权限为 **Object Read only** 的 R2 API 令牌，将生成的 S3 访问密钥 ID 和密钥填入 `R2_ACCESS_KEY_ID`、`R2_SECRET_ACCESS_KEY`，并从控制台复制 S3 API 端点。选择 `STORAGE_DRIVER=r2`，填写 `R2_ENDPOINT` 和 `R2_BUCKET`，按需设置 `R2_PREFIX`。默认使用 `DOWNLOAD_MODE=proxy` 保持同域下载。

#### 本地模式

```dotenv
STORAGE_DRIVER=local
LOCAL_ROOT=/www/wwwroot/files.example.com/files
DOWNLOAD_MODE=proxy
```

先创建 `LOCAL_ROOT`，仅放用于公开下载的文件。不要使用项目根目录、`public/` 或含有私密数据的目录。给予本站 PHP-FPM 对目录和文件的读取权限、对目录的遍历权限，无需给它写权限；只允许可信管理员维护文件。若启用了 `open_basedir`，需允许 PHP 访问此目录。该模式无需填写 `R2_*` 配置。

切换模式只需更新 `.env`，不会自动复制或同步文件。切到 `local` 时，若原先使用 `presigned`，须改成 `proxy`，并检查部署环境没有用同名环境变量覆盖新配置。

### 3. 在 aaPanel 设置伪静态

在「网站 → 站点设置 → 伪静态」中保存以下规则。保留 aaPanel 生成的 Nginx 站点配置，无需直接编辑配置文件。已有规则的站点可先验证子目录和文件直链，避免重复添加。

```nginx
if (!-e $request_filename) {
    rewrite ^ /index.php last;
}
```

首页可由 Nginx 的默认首页规则打开。数据目录和文件位于站点运行目录之外，伪静态规则会把相应请求交给 PHP 入口，同时保留浏览器中的原始 URL。磁盘上已有的主题 CSS、JS 和图标照常加载。首页正常、点击子目录却返回 Nginx 的 `404` 时，先检查该规则是否保存，以及运行目录下是否有和下载路径同名的文件或目录。

### 4. 验证与更新

- 用浏览器打开 HTTPS 首页，再进入一个数据子目录，确认目录列表、样式和文件信息正常。
- 复制页面上一个非空文件的链接并打开。`proxy` 模式的下载使用本站域名，带 `Range: bytes=0-0` 的请求应返回 `206` 和 1 字节内容。`presigned` 模式应返回 `307` 并跳转到 R2。
- 确认访问 `/.env` 时返回 `403` 或 `404`。
- 更新时替换 `public/` 内的程序，保留同级的 `.env` 以及 aaPanel 中已有的运行目录和伪静态设置。

## 文件浏览与下载

目录 URL 以 `/` 结尾，文件 URL 使用相对于浏览根目录的路径。以点开头的路径段会隐藏。`/robots.txt` 以及 `resources/themes/bootstrap/` 下的样式、图标和脚本使用原版站点路径。列表和文件信息弹窗默认以 `Asia/Shanghai`（UTC+8）显示修改时间。弹窗显示与列表一致的易读容量，并在括号内保留精确字节数。原版 Bootstrap 主题沿用项目的 BootCDN 依赖。

代理下载会占用 PHP-FPM 连接，并以附件形式传输原始文件字节。R2 代理下载响应保留 R2 提供的 HTTP ETag；签名模式下，下载响应头由 R2 的对象元数据决定。

R2 模式先读取当前目录的所有列表分页（不递归扫描子目录），过滤隐藏项后统一排序：目录在前，文件在后，各组按不区分大小写的自然顺序排列。之后再按每页 1000 项展示，因此不会在显示文件后又出现目录。每次翻页都会重新读取当前目录，大目录的请求数和内存开销随条目数增加；若目录内容在翻页期间发生变化，建议从第一页重新浏览。

本地模式按目录优先、名称自然排序展示当前目录。点文件、符号链接和特殊文件不参与浏览或下载，根目录的 `index.php`、`resources` 和 `robots.txt` 路径保留给站点程序。本地下载发送 `Last-Modified`，可处理不带 `If-Range` 的单段请求。带 `If-Range` 时返回完整文件，避免用缺少强校验标识的分段来续传。旧版 `?dir=`、哈希、目录 ZIP 和索引跳转功能未迁移。

## 更新日志

### 1.0.2

- R2 目录按原版规则排序：所有目录排在文件前，两个分组各自按不区分大小写的自然顺序排列。排序后再分页，避免目录夹在文件之间。
- 恢复本地目录浏览，可通过 `STORAGE_DRIVER=local` 启用。按目录优先、名称自然排序，沿用中文界面、同域下载、`HEAD` 和单段 `Range`。
- 新增可选 `SITE_NAME`，在浏览器标签页标题中显示站点名称；留空保持原有标题。
- 补充两种存储模式的配置、权限、切换和升级说明。已有 R2 部署无需更改配置。
