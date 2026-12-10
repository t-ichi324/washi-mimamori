<?php
/**
 * washi-mimamori の読み込み口。public/index.php と bin/check.php が最初に require する。
 * フレームワークは使わない。src/ のクラスを読み、文字コードとタイムゾーンをそろえるだけ。
 */
declare(strict_types=1);

foreach (['Config', 'Access', 'Gate', 'Store', 'Fetcher', 'Mailer', 'Monitor', 'View'] as $class) {
    require __DIR__ . "/$class.php";
}

mb_internal_encoding('UTF-8');

/** HTML エスケープ */
function h(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
