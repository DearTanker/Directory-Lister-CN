# Directory-Lister-CN

基于 [DirectoryLister 2.7.2](https://github.com/DirectoryLister/DirectoryLister/releases/tag/2.7.2) 的对象存储目录浏览站点。R2 是首个后端。站点公开提供目录浏览和下载，R2 桶保持私有。文件由站外工具上传。

当前版本：[1.0.1（下载与更新日志）](https://github.com/DearTanker/Directory-Lister-CN/releases/tag/cn-object-v1.0.1)。

## 使用 aaPanel 部署

### 1. 创建站点并上传发布包

在 aaPanel 的「网站」中创建站点，选择 64 位 PHP 8.3 或以上的 8.x 版本，确认 PHP 已启用 OpenSSL、SimpleXML 和 `allow_url_fopen`。部署后通过站点的 HTTPS 域名访问。项目使用 PHP 原生 HTTPS 流和 S3 签名，无需安装 Composer 或上传 `vendor/`。

解压发布 ZIP，把其中的 `public/` 上传到站点目录。通过 SSH 上传或解包时，将程序文件设为 aaPanel 站点使用的属主和组（例如 `www:www`），目录权限可设为 `755`，文件权限可设为 `644`。在「网站 → 站点设置 → 网站目录」中，手动将运行目录设为 `/public`。

### 2. 配置 R2 和 `.env`

在 Cloudflare R2 中准备私有桶并上传文件，创建一个限制在该桶、权限为 **Object Read only** 的 R2 API 令牌。使用创建令牌后显示的 S3 访问密钥 ID 和密钥，并从 R2 控制台复制 S3 API 端点。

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
| `STORAGE_DRIVER` | 对象存储后端，当前支持 `r2`。 |
| `R2_ENDPOINT` | R2 S3 API HTTPS 地址，需要填入 Cloudflare 账户 ID。若存储桶指定了管辖区，使用对应的端点。 |
| `R2_BUCKET` | 目标私有桶的名称。 |
| `R2_PREFIX` | 对外浏览的根前缀。留空浏览桶根，如填 `releases/`，其中的 `releases/linux/app.zip` 将映射到本站的 `/linux/app.zip`。 |
| `R2_ACCESS_KEY_ID`、`R2_SECRET_ACCESS_KEY` | 限定到目标桶的 **Object Read only** 凭据。 |
| `DOWNLOAD_MODE` | `proxy`（默认）通过站点流式下载，支持 `HEAD` 和单段 `Range`。`presigned` 从同一站内 URL 跳转到 5 分钟有效的 R2 签名链接。 |

### 3. 在 aaPanel 设置伪静态

在「网站 → 站点设置 → 伪静态」中保存以下规则。保留 aaPanel 生成的 Nginx 站点配置，无需直接编辑配置文件。已有规则的站点可先验证子目录和文件直链，避免重复添加。

```nginx
if (!-e $request_filename) {
    rewrite ^ /index.php last;
}
```

首页可由 Nginx 的默认首页规则打开。R2 目录和文件在服务器磁盘上没有对应路径，伪静态规则会把这些请求在站内交给 PHP 入口，同时保留浏览器中的原始 URL。磁盘上已有的主题 CSS、JS 和图标照常加载。首页正常、点击子目录却返回 Nginx 的 `404` 时，先检查该规则是否保存，以及站点目录下是否有和 R2 路径同名的本地文件或目录。

### 4. 验证与更新

- 用浏览器打开 HTTPS 首页，再进入一个 R2 子目录，确认目录列表、样式和文件信息正常。
- 复制页面上一个实际文件的链接并打开。`proxy` 模式的下载使用本站域名，带 `Range: bytes=0-0` 的请求应返回 `206` 和 1 字节内容。`presigned` 模式应返回 `307` 并跳转到 R2。
- 确认访问 `/.env` 时返回 `403` 或 `404`。
- 更新时替换 `public/` 内的程序，保留同级的 `.env` 以及 aaPanel 中已有的运行目录和伪静态设置。

## 文件浏览与下载

目录 URL 以 `/` 结尾，文件 URL 使用对象的相对路径。以点开头的路径段会隐藏。`/robots.txt` 以及 `resources/themes/bootstrap/` 下的样式、图标和脚本使用原版站点路径。文件列表使用 R2 分页顺序，列表和文件信息弹窗默认以 `Asia/Shanghai`（UTC+8）显示修改时间。弹窗显示与列表一致的易读容量，并在括号内保留精确字节数，不发起额外的 R2 请求。下载响应保留 HTTP ETag 用于断点续传。原版 Bootstrap 主题沿用项目的 BootCDN 依赖。

代理下载会占用 PHP-FPM 连接，并以附件形式传输 R2 中存储的原始文件字节。签名模式下，下载响应头由 R2 的对象元数据决定。

已有本地目录部署迁移时，先将文件上传到 R2，再设置桶、根前缀和路由。本迭代移除了旧的本地遍历、哈希、ZIP 和索引跳转功能。
