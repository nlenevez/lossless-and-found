<?php
declare(strict_types=1);

use Laf\App;
use Laf\Config;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/src/Http/View.php';   // e() helper

Config::load();
App::securityHeaders(App::handle())->send();
