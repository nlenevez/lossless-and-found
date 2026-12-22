<?php use function Laf\Http\e; ?>
<!doctype html>
<html lang="en" data-look="<?= e(\Laf\Web\Page::look($s ?? null)) ?>" data-theme="<?= e(\Laf\Web\Page::theme($s ?? null)) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title ?? 'Lossless and Found') ?></title>
<link rel="icon" href="<?= e(\Laf\Http\asset('/assets/icons/favicon.svg')) ?>" type="image/svg+xml">
<link rel="icon" href="<?= e(\Laf\Http\asset('/assets/icons/favicon-32.png')) ?>" sizes="32x32" type="image/png">
<link rel="apple-touch-icon" href="<?= e(\Laf\Http\asset('/assets/icons/apple-touch-icon.png')) ?>">
<meta name="apple-mobile-web-app-title" content="L&amp;F">
<meta name="theme-color" content="#000000" media="(prefers-color-scheme: dark)"><meta name="theme-color" content="#f2f2f2" media="(prefers-color-scheme: light)">
<link rel="stylesheet" href="<?= e(\Laf\Http\asset('/assets/css/app.css')) ?>">
<?= $extraHead ?? '' ?>
<?= \Laf\Web\Page::lookStyles(\Laf\Web\Page::look($s ?? null)) ?>
</head>
