<?php
/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Writes languages/stripe.pot from every literal __('…', 'stripe'), _e('…', 'stripe') and _x('…', 'context', 'stripe').
 * Usage: php tools/make-pot.php
 */

$root  = dirname(__DIR__);
$files = array('index.php', 'settings.php');
$it    = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if ($file->getExtension() === 'php') {
        $files[] = substr($file->getPathname(), strlen($root) + 1);
    }
}
sort($files);

$strings = array();
$str     = '\'((?:\\\\.|[^\'\\\\])*)\'';
$pattern = '/\b(?:__|_e)\(\s*' . $str . '\s*,\s*\'stripe\'\s*\)|\b_x\(\s*' . $str . '\s*,\s*' . $str . '\s*,\s*\'stripe\'\s*\)/';
$unescape = static fn (string $raw): string => str_replace(array("\\'", '\\\\'), array("'", '\\'), $raw);
foreach ($files as $file) {
    foreach (file($root . '/' . $file) as $n => $line) {
        if (preg_match_all($pattern, $line, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $context                                           = isset($hit[3]) && $hit[3] !== '' ? $unescape($hit[3]) : '';
                $text                                              = $unescape($hit[1] !== '' ? $hit[1] : $hit[2]);
                $strings[$context . "\x04" . $text][] = $file . ':' . ($n + 1);
            }
        }
    }
}

preg_match('/^Version:\s*(\S+)/m', (string) file_get_contents($root . '/index.php'), $v);
$esc = static fn (string $s): string => addcslashes($s, "\"\\\n");
$out = "msgid \"\"\nmsgstr \"\"\n"
    . '"Project-Id-Version: Stripe Payment ' . ($v[1] ?? '') . "\\n\"\n"
    . "\"Report-Msgid-Bugs-To: https://github.com/mindstellar/shopclass-plugin-stripe/issues\\n\"\n"
    . "\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n"
    . "\"Content-Transfer-Encoding: 8bit\\n\"\n\"Plural-Forms: nplurals=2; plural=(n != 1);\\n\"\n\"Language: \\n\"\n";
ksort($strings);
foreach ($strings as $key => $refs) {
    [$context, $text] = explode("\x04", (string) $key, 2);
    $out .= "\n#: " . implode("\n#: ", array_unique($refs)) . "\n" . ($context !== '' ? 'msgctxt "' . $esc($context) . "\"\n" : '') . "msgid \"" . $esc($text) . "\"\nmsgstr \"\"\n";
}
file_put_contents($root . '/languages/stripe.pot', $out);
echo count($strings) . " strings\n";
