<?php

use DirectoryLister\DirectoryLister;

$escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$formatSize = static function (?int $size): string {
    if ($size === null) {
        return '-';
    }

    $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
    $unit = 0;
    while ($size >= 1024 && $unit < count($units) - 1) {
        $size /= 1024;
        $unit++;
    }

    return ($unit === 0 ? (string) $size : number_format($size, 2)) . ' ' . $units[$unit];
};
$current = array_key_last($breadcrumbs);
$fileTypes = require dirname(__DIR__, 2) . '/fileTypes.php';
$projectRoot = dirname(__DIR__, 3);
$displayTimezone = new DateTimeZone('Asia/Shanghai');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <title><?= $escape(($siteName === '' ? '' : $siteName . ' - ') . '目录列表：/' . $key) ?></title>
    <link rel="shortcut icon" href="/resources/themes/bootstrap/img/folder.png">
    <link rel="stylesheet" href="//cdn.bootcdn.net/ajax/libs/twitter-bootstrap/3.3.4/css/bootstrap.min.css">
    <link rel="stylesheet" href="//cdn.bootcdn.net/ajax/libs/font-awesome/4.3.0/css/font-awesome.min.css">
    <link rel="stylesheet" type="text/css" href="/resources/themes/bootstrap/css/style.css">
    <script type="text/javascript" src="//cdn.bootcdn.net/ajax/libs/jquery/2.1.3/jquery.min.js"></script>
    <script type="text/javascript" src="//cdn.bootcdn.net/ajax/libs/twitter-bootstrap/3.3.4/js/bootstrap.min.js"></script>
    <script type="text/javascript" src="/resources/themes/bootstrap/js/directorylister.js?v=file-size"></script>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta charset="utf-8">
    <?php if (is_file($projectRoot . '/analytics.inc')) { include $projectRoot . '/analytics.inc'; } ?>
</head>
<body>
    <div id="page-navbar" class="navbar navbar-default navbar-fixed-top">
        <div class="container">
            <p class="navbar-text">
                <?php foreach ($breadcrumbs as $url => $label): ?>
                    <?php if ($url !== $current): ?>
                        <a href="<?= $escape($url) ?>"><?= $escape($label) ?></a>
                        <span class="divider">/</span>
                    <?php else: ?>
                        <?= $escape($label) ?>
                    <?php endif; ?>
                <?php endforeach; ?>
            </p>
            <div class="navbar-right">
                <ul id="page-top-nav" class="nav navbar-nav">
                    <li><a href="#" id="page-top-link" aria-label="返回顶部"><i class="fa fa-arrow-circle-up fa-lg" aria-hidden="true"></i></a></li>
                </ul>
            </div>
        </div>
    </div>

    <div id="page-content" class="container">
        <?php include is_file($projectRoot . '/header.php') ? $projectRoot . '/header.php' : __DIR__ . '/default_header.php'; ?>
        <div id="directory-list-header">
            <div class="row">
                <div class="col-md-7 col-sm-6 col-xs-10">名称</div>
                <div class="col-md-2 col-sm-2 col-xs-2 text-right">大小</div>
                <div class="col-md-3 col-sm-4 hidden-xs text-right">修改时间（UTC+8）</div>
            </div>
        </div>
        <ul id="directory-listing" class="nav nav-pills nav-stacked">
            <?php if ($parent !== null): ?>
                <li>
                    <a href="<?= $escape($parent) ?>" class="clearfix" aria-label="上一级目录">
                        <div class="row">
                            <span class="file-name col-md-7 col-sm-6 col-xs-9"><i class="fa fa-level-up fa-fw" aria-hidden="true"></i> ..</span>
                            <span class="file-size col-md-2 col-sm-2 col-xs-3 text-right">-</span>
                            <span class="file-modified col-md-3 col-sm-4 hidden-xs text-right">-</span>
                        </div>
                    </a>
                </li>
            <?php endif; ?>
            <?php foreach ($entries as $entry): ?>
                <?php
                    $directory = $entry['directory'];
                    $name = substr(strrchr('/' . rtrim($entry['key'], '/'), '/'), 1);
                    $size = $formatSize($entry['size']);
                    $time = $entry['modified'] === null ? '-' : DateTimeImmutable::createFromInterface($entry['modified'])
                        ->setTimezone($displayTimezone)->format('Y-m-d H:i:s');
                    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                    $icon = $directory ? 'fa-folder' : ($fileTypes[$extension] ?? $fileTypes['blank']);
                ?>
                <li>
                    <a href="<?= $escape(DirectoryLister::url($entry['key'])) ?>" class="clearfix">
                        <div class="row">
                            <span class="file-name col-md-7 col-sm-6 col-xs-9"><i class="fa <?= $escape($icon) ?> fa-fw" aria-hidden="true"></i> <?= $escape($name) ?></span>
                            <span class="file-size col-md-2 col-sm-2 col-xs-3 text-right"><?= $escape($size) ?></span>
                            <span class="file-modified col-md-3 col-sm-4 hidden-xs text-right"><?= $escape($time) ?></span>
                        </div>
                    </a>
                    <?php if (!$directory): ?>
                        <a href="#file-info-modal" class="file-info-button" aria-label="文件详情：<?= $escape($name) ?>"
                            data-toggle="modal" data-name="<?= $escape($name) ?>"
                            data-size="<?= $escape((string) $entry['size']) ?>" data-size-readable="<?= $escape($size) ?>"
                            data-time="<?= $escape($time) ?>"><i class="fa fa-info-circle" aria-hidden="true"></i></a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
            <?php if ($entries === []): ?>
                <li class="text-muted">此页没有可显示的文件或目录。</li>
            <?php endif; ?>
        </ul>
        <?php if ($next !== null): ?>
            <ul class="pager"><li class="next"><a rel="next" href="<?= $escape($next) ?>">下一页 &rarr;</a></li></ul>
        <?php endif; ?>
    </div>

    <?php include is_file($projectRoot . '/footer.php') ? $projectRoot . '/footer.php' : __DIR__ . '/default_footer.php'; ?>

    <div id="file-info-modal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="file-info-title">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal" aria-label="关闭">&times;</button>
                    <h4 id="file-info-title" class="modal-title"></h4>
                </div>
                <div class="modal-body">
                    <table id="file-info" class="table table-bordered">
                        <tbody>
                            <tr><th scope="row" class="table-title">大小</th><td id="file-info-size"></td></tr>
                            <tr><th scope="row" class="table-title">修改时间（UTC+8）</th><td id="file-info-time"></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
