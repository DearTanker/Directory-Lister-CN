# Directory-Lister-CN
Fork from https://github.com/DirectoryLister/DirectoryLister

# 说明

基于 DirectoryLister 最后一个 V2 系列版本 2.7.2

## Cloudflare R2 对象存储版

对象存储版从 Cloudflare R2 私有桶读取文件，提供公开目录浏览和下载，默认通过部署站点代理下载。部署方法见 [feat/object-storage 分支](https://github.com/DearTanker/Directory-Lister-CN/tree/feat/object-storage#readme)。

# 改了什么

- 增加 robots.txt，设置为不允许抓取任何内容；
- 更换 js/css 源为 BootCDN。
